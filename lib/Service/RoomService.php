<?php

declare(strict_types=1);

namespace OCA\RoomVox\Service;

use OCA\RoomVox\AppInfo\Application;
use OCA\RoomVox\AuditLog\AuditLogger;
use OCA\RoomVox\Exception\EmailAlreadyUsedException;
use OCP\IAppConfig;
use OCP\Security\ICrypto;
use OCP\Security\ISecureRandom;
use Psr\Log\LoggerInterface;

class RoomService {
    private const ROOM_PREFIX = 'room/';
    private const ROOMS_INDEX_KEY = 'rooms_index';
    private const USER_PREFIX = 'rb_';
    private const FEED_SECRET_PREFIX = 'rvxf_';
    private const FEED_SECRET_LENGTH = 40;

    /** @var array<string, string>|null Cached email → userId map (built once per request) */
    private ?array $emailToUserId = null;

    public function __construct(
        private IAppConfig $appConfig,
        private ICrypto $crypto,
        private ISecureRandom $secureRandom,
        private LoggerInterface $logger,
        private AuditLogger $auditLogger,
    ) {
    }

    /**
     * Get all rooms
     * @return array<string, array>
     */
    public function getAllRooms(): array {
        $roomIds = $this->getRoomIds();
        $rooms = [];

        foreach ($roomIds as $roomId) {
            $room = $this->getRoom($roomId);
            if ($room !== null) {
                $rooms[$roomId] = $room;
            }
        }

        return $rooms;
    }

    /**
     * Get a single room by ID
     */
    public function getRoom(string $roomId): ?array {
        $json = $this->appConfig->getValueString(
            Application::APP_ID,
            self::ROOM_PREFIX . $roomId,
            ''
        );

        if ($json === '') {
            return null;
        }

        $room = json_decode($json, true);
        if (!is_array($room)) {
            return null;
        }

        // Migrate legacy fields to new model (roomNumber + address)
        if (isset($room['building']) && !isset($room['roomNumber'])) {
            $building = $room['building'] ?? '';
            $address = $room['address'] ?? '';

            if ($building !== '' && $address !== '') {
                $room['address'] = $building . ', ' . $address;
            } elseif ($building !== '') {
                $room['address'] = $building;
            }

            $room['roomNumber'] = '';
            unset($room['building'], $room['floor'], $room['location']);
        } elseif (!empty($room['location']) && !isset($room['roomNumber'])) {
            $room['address'] = $room['location'];
            $room['roomNumber'] = '';
            unset($room['location']);
        }

        // Decrypt SMTP password if present
        if (!empty($room['smtpConfig']['password'])) {
            try {
                $room['smtpConfig']['password'] = $this->crypto->decrypt($room['smtpConfig']['password']);
            } catch (\Exception $e) {
                $room['smtpConfig']['password'] = '';
            }
        }

        return $room;
    }

    /**
     * Get room by service account userId (rb_*)
     */
    public function getRoomByUserId(string $userId): ?array {
        if (!str_starts_with($userId, self::USER_PREFIX)) {
            return null;
        }

        $roomId = substr($userId, strlen(self::USER_PREFIX));
        return $this->getRoom($roomId);
    }

    /**
     * Find the room that holds an email address, if any.
     *
     * Addresses are compared case-insensitively and with any "mailto:" prefix
     * stripped, because that is how they reach us from CalDAV and from CSV
     * imports. Passing $ignoreRoomId skips one room, so a room keeping its own
     * address on update does not conflict with itself.
     *
     * @return array|null The conflicting room, or null when the address is free
     */
    public function findRoomByEmail(string $email, ?string $ignoreRoomId = null): ?array {
        $needle = self::normaliseEmail($email);
        if ($needle === '') {
            return null;
        }

        foreach ($this->getAllRooms() as $room) {
            if ($ignoreRoomId !== null && $room['id'] === $ignoreRoomId) {
                continue;
            }

            $candidate = self::normaliseEmail((string)($room['email'] ?? ''));
            if ($candidate !== '' && $candidate === $needle) {
                return $room;
            }
        }

        return null;
    }

    private static function normaliseEmail(string $email): string {
        return mb_strtolower(trim(self::stripMailto($email)));
    }

    /**
     * Refuse an email address that another room already uses.
     *
     * @throws EmailAlreadyUsedException
     */
    private function assertEmailIsFree(string $email, ?string $ignoreRoomId = null): void {
        $conflict = $this->findRoomByEmail($email, $ignoreRoomId);
        if ($conflict !== null) {
            throw new EmailAlreadyUsedException($email, $conflict['id']);
        }
    }

    /**
     * Create a new room
     *
     * @throws EmailAlreadyUsedException When another room already uses the address
     */
    public function createRoom(array $data): array {
        // Reject a taken address before allocating an id, so a refused create
        // leaves nothing behind.
        if (!empty($data['email'])) {
            $this->assertEmailIsFree((string)$data['email']);
        }

        $roomId = self::generateSlug($data['name']);
        $userId = self::USER_PREFIX . $roomId;

        // Ensure unique ID. Without an address of its own the room gets
        // {id}@roomvox.local, which another room may already hold by hand, so
        // the id has to leave that address free as well.
        $existingIds = $this->getRoomIds();
        $baseId = $roomId;
        $counter = 1;
        while (in_array($roomId, $existingIds)
            || (empty($data['email']) && $this->findRoomByEmail($roomId . '@roomvox.local') !== null)) {
            $roomId = $baseId . '-' . $counter;
            $userId = self::USER_PREFIX . $roomId;
            $counter++;
        }

        $room = [
            'id' => $roomId,
            'userId' => $userId,
            'name' => $data['name'],
            'email' => !empty($data['email']) ? $data['email'] : $roomId . '@roomvox.local',
            'description' => $data['description'] ?? '',
            'responsibleContact' => mb_substr((string)($data['responsibleContact'] ?? ''), 0, 255),
            'capacity' => (int)($data['capacity'] ?? 0),
            'roomNumber' => $data['roomNumber'] ?? '',
            'floor' => $data['floor'] ?? '',
            'roomType' => $data['roomType'] ?? 'meeting-room',
            'address' => $data['address'] ?? '',
            'facilities' => $data['facilities'] ?? [],
            'autoAccept' => (bool)($data['autoAccept'] ?? false),
            'groupId' => $data['groupId'] ?? null,
            'availabilityRules' => $data['availabilityRules'] ?? ['enabled' => false, 'rules' => []],
            'maxBookingHorizon' => (int)($data['maxBookingHorizon'] ?? 0),
            'active' => true,
            'calendarUri' => '',
            'smtpConfig' => null,
            'exchangeConfig' => null,
            // External iCal feed: opt-in per room, no secret until enabled.
            'feedEnabled' => false,
            'feedSecret' => null,
            'createdAt' => date('c'),
        ];

        // Handle SMTP config
        if (!empty($data['smtpConfig'])) {
            $room['smtpConfig'] = $this->prepareSMTPConfig($data['smtpConfig']);
        }

        $this->saveRoom($room);
        $this->addRoomId($roomId);

        $this->logger->info("Room created: {$roomId} ({$room['name']})");

        return $room;
    }

    /**
     * Create a room together with its calendar, or neither.
     *
     * The room lives in app config and its calendar in CalDAV, with no
     * transaction spanning both. A room whose calendar could not be created is
     * permanently unbookable, and the public API used to report it as free
     * (issue #44), so a failed provisioning removes the room again.
     *
     * @throws EmailAlreadyUsedException When another room already uses the address
     * @throws \Throwable When the calendar cannot be created; the room is gone again
     */
    public function createRoomWithCalendar(array $data, CalDAVService $calDAVService): array {
        $room = $this->createRoom($data);

        try {
            $calendarUri = $calDAVService->provisionCalendar($room['userId']);
        } catch (\Throwable $e) {
            $this->deleteRoom($room['id']);
            throw $e;
        }

        $this->setCalendarUri($room['id'], $calendarUri);
        $room['calendarUri'] = $calendarUri;

        return $room;
    }

    /**
     * Update an existing room
     *
     * @throws EmailAlreadyUsedException When another room already uses the address
     */
    public function updateRoom(string $roomId, array $data): ?array {
        $room = $this->getRoom($roomId);
        if ($room === null) {
            return null;
        }

        // Only a changed address is checked. The editor always sends the
        // whole form, so checking an unchanged one would lock every edit of
        // rooms that already shared an address before this check existed.
        if (!empty($data['email'])
            && self::normaliseEmail((string)$data['email']) !== self::normaliseEmail((string)($room['email'] ?? ''))) {
            $this->assertEmailIsFree((string)$data['email'], $roomId);
        }

        $updatableFields = ['name', 'email', 'description', 'responsibleContact', 'capacity', 'roomNumber', 'floor', 'roomType', 'address', 'facilities', 'autoAccept', 'active', 'groupId', 'availabilityRules', 'maxBookingHorizon'];

        foreach ($updatableFields as $field) {
            if (array_key_exists($field, $data)) {
                $room[$field] = $data[$field];
            }
        }

        // Ensure correct types + clamp string lengths
        $room['capacity'] = (int)$room['capacity'];
        $room['autoAccept'] = (bool)$room['autoAccept'];
        $room['active'] = (bool)$room['active'];
        $room['responsibleContact'] = mb_substr((string)($room['responsibleContact'] ?? ''), 0, 255);

        // Handle SMTP config update
        if (array_key_exists('smtpConfig', $data)) {
            if ($data['smtpConfig'] === null) {
                $room['smtpConfig'] = null;
            } else {
                $room['smtpConfig'] = $this->prepareSMTPConfig($data['smtpConfig']);
            }
        }

        // Handle Exchange config update
        if (array_key_exists('exchangeConfig', $data)) {
            if ($data['exchangeConfig'] === null) {
                $room['exchangeConfig'] = null;
            } else {
                $room['exchangeConfig'] = $this->prepareExchangeConfig(
                    $data['exchangeConfig'],
                    $room['exchangeConfig'] ?? null
                );
            }
        }

        $this->saveRoom($room);

        $this->logger->info("Room updated: {$roomId}");

        return $room;
    }

    /**
     * Generate a fresh external-feed secret for a room and enable the feed.
     * Rotating invalidates any previously shared feed URL. Returns the new
     * secret, or null if the room does not exist.
     */
    public function rotateFeedSecret(string $roomId): ?string {
        $room = $this->getRoom($roomId);
        if ($room === null) {
            return null;
        }

        $secret = self::FEED_SECRET_PREFIX . $this->secureRandom->generate(
            self::FEED_SECRET_LENGTH,
            ISecureRandom::CHAR_ALPHANUMERIC
        );

        $rotated = !empty($room['feedEnabled']);
        $room['feedSecret'] = $secret;
        $room['feedEnabled'] = true;
        $this->saveRoom($room);
        $this->auditLogger->log('roomvox.room_feed.enabled', $rotated ? 'Secret of the external feed of room %s was rotated' : 'External feed of room %s was enabled', [
            'roomId' => $roomId,
            'rotated' => $rotated,
        ]);

        // Never log the secret itself.
        $this->logger->info("Feed secret rotated for room: {$roomId}");

        return $secret;
    }

    /**
     * Disable the external feed for a room. The secret is cleared so a
     * re-enable generates a fresh URL (a leaked URL stays dead).
     */
    public function disableFeed(string $roomId): bool {
        $room = $this->getRoom($roomId);
        if ($room === null) {
            return false;
        }

        $room['feedEnabled'] = false;
        $room['feedSecret'] = null;
        $this->saveRoom($room);
        $this->auditLogger->log('roomvox.room_feed.disabled', 'External feed of room %s was disabled', ['roomId' => $roomId]);

        $this->logger->info("Feed disabled for room: {$roomId}");

        return true;
    }

    /**
     * Resolve a room by its feed secret. Only feed-enabled rooms match.
     * Comparison is timing-safe. Returns the room array or null.
     */
    public function findRoomByFeedSecret(string $secret): ?array {
        if (!str_starts_with($secret, self::FEED_SECRET_PREFIX)) {
            return null;
        }

        foreach ($this->getRoomIds() as $roomId) {
            $room = $this->getRoom($roomId);
            if ($room === null || empty($room['feedEnabled'])) {
                continue;
            }
            $stored = $room['feedSecret'] ?? '';
            if (is_string($stored) && $stored !== '' && hash_equals($stored, $secret)) {
                return $room;
            }
        }

        return null;
    }

    /**
     * Delete a room
     */
    public function deleteRoom(string $roomId): bool {
        $room = $this->getRoom($roomId);
        if ($room === null) {
            return false;
        }

        $this->appConfig->deleteKey(Application::APP_ID, self::ROOM_PREFIX . $roomId);
        $this->removeRoomId($roomId);

        $this->logger->info("Room deleted: {$roomId}");

        return true;
    }

    /**
     * Set the calendar URI for a room (called after provisioning)
     */
    public function setCalendarUri(string $roomId, string $calendarUri): void {
        $room = $this->getRoom($roomId);
        if ($room !== null) {
            $room['calendarUri'] = $calendarUri;
            $this->saveRoom($room);
        }
    }

    /**
     * Check if a uid belongs to a room service account
     */
    public function isRoomAccount(string $uid): bool {
        if (!str_starts_with($uid, self::USER_PREFIX)) {
            return false;
        }

        $roomId = substr($uid, strlen(self::USER_PREFIX));
        return $this->getRoom($roomId) !== null;
    }

    /**
     * Check if a CalDAV principal URI belongs to a room
     */
    public function isRoomPrincipal(string $principalUri): bool {
        $userId = $this->extractUserIdFromPrincipal($principalUri);
        if ($userId === null) {
            return false;
        }

        return $this->isRoomAccount($userId);
    }

    /**
     * Get room ID from a CalDAV principal URI
     */
    public function getRoomIdByPrincipal(string $principalUri): ?string {
        $userId = $this->extractUserIdFromPrincipal($principalUri);
        if ($userId === null || !str_starts_with($userId, self::USER_PREFIX)) {
            return null;
        }

        $roomId = substr($userId, strlen(self::USER_PREFIX));
        return $this->getRoom($roomId) !== null ? $roomId : null;
    }

    /**
     * Extract user ID from principal URI (principals/users/rb_xxx → rb_xxx)
     */
    public function extractUserIdFromPrincipal(string $principalUri): ?string {
        $prefix = 'principals/users/';
        if (str_starts_with($principalUri, $prefix)) {
            return substr($principalUri, strlen($prefix));
        }

        // Also handle mailto: format — match room email or SMTP username
        if (str_starts_with(strtolower($principalUri), 'mailto:')) {
            $email = strtolower(substr($principalUri, 7));
            return $this->getEmailToUserIdMap()[$email] ?? null;
        }

        return null;
    }

    /**
     * Get cached email → userId map (built once per request).
     * Maps both room email and SMTP username to the room's userId.
     * @return array<string, string>
     */
    private function getEmailToUserIdMap(): array {
        if ($this->emailToUserId === null) {
            $this->emailToUserId = [];
            foreach ($this->getAllRooms() as $room) {
                $email = strtolower($room['email'] ?? '');
                if ($email !== '') {
                    $this->emailToUserId[$email] = $room['userId'];
                }
                $smtpUser = strtolower($room['smtpConfig']['username'] ?? '');
                if ($smtpUser !== '' && !isset($this->emailToUserId[$smtpUser])) {
                    $this->emailToUserId[$smtpUser] = $room['userId'];
                }
            }
        }
        return $this->emailToUserId;
    }

    /**
     * Get all room IDs
     * @return string[]
     */
    private function getRoomIds(): array {
        $json = $this->appConfig->getValueString(
            Application::APP_ID,
            self::ROOMS_INDEX_KEY,
            '[]'
        );

        $ids = json_decode($json, true);
        return is_array($ids) ? $ids : [];
    }

    /**
     * Add a room ID to the index
     */
    private function addRoomId(string $roomId): void {
        $ids = $this->getRoomIds();
        if (!in_array($roomId, $ids)) {
            $ids[] = $roomId;
            $this->appConfig->setValueString(
                Application::APP_ID,
                self::ROOMS_INDEX_KEY,
                json_encode($ids)
            );
        }
    }

    /**
     * Remove a room ID from the index
     */
    private function removeRoomId(string $roomId): void {
        $ids = $this->getRoomIds();
        $ids = array_values(array_filter($ids, fn($id) => $id !== $roomId));
        $this->appConfig->setValueString(
            Application::APP_ID,
            self::ROOMS_INDEX_KEY,
            json_encode($ids)
        );
    }

    /**
     * Save room data to app config
     */
    private function saveRoom(array $room): void {
        // Encrypt SMTP password before saving
        $roomToSave = $room;
        if (!empty($roomToSave['smtpConfig']['password'])) {
            $roomToSave['smtpConfig']['password'] = $this->crypto->encrypt($roomToSave['smtpConfig']['password']);
        }

        $this->appConfig->setValueString(
            Application::APP_ID,
            self::ROOM_PREFIX . $room['id'],
            json_encode($roomToSave)
        );
    }

    /**
     * Prepare SMTP config (validate and structure)
     */
    private function prepareSMTPConfig(array $config): array {
        return [
            'host' => $config['host'] ?? '',
            'port' => (int)($config['port'] ?? 587),
            'username' => $config['username'] ?? '',
            'password' => $config['password'] ?? '',
            'encryption' => $config['encryption'] ?? 'tls',
        ];
    }

    /**
     * Prepare Exchange config (validate and structure).
     * Preserves lastSyncToken/lastSyncAt/lastError from existing config.
     */
    private function prepareExchangeConfig(array $config, ?array $existing): array {
        return [
            'resourceEmail' => $config['resourceEmail'] ?? ($existing['resourceEmail'] ?? ''),
            'syncEnabled' => (bool)($config['syncEnabled'] ?? ($existing['syncEnabled'] ?? true)),
            'lastSyncToken' => $existing['lastSyncToken'] ?? null,
            'lastSyncAt' => $existing['lastSyncAt'] ?? null,
            'lastError' => $existing['lastError'] ?? null,
            'initialSyncStatus' => $existing['initialSyncStatus'] ?? null,
            'initialSyncError' => $existing['initialSyncError'] ?? null,
            'webhookSubscriptionId' => $existing['webhookSubscriptionId'] ?? null,
            'webhookExpiresAt' => $existing['webhookExpiresAt'] ?? null,
            'webhookClientState' => $existing['webhookClientState'] ?? null,
        ];
    }

    /**
     * Update Exchange sync state fields (called by ExchangeSyncService).
     */
    public function updateExchangeSyncState(string $roomId, ?string $deltaToken, ?string $lastError): void {
        $room = $this->getRoom($roomId);
        if ($room === null || $room['exchangeConfig'] === null) {
            return;
        }

        if ($deltaToken !== null) {
            $room['exchangeConfig']['lastSyncToken'] = $deltaToken;
        }
        $room['exchangeConfig']['lastSyncAt'] = date('c');
        $room['exchangeConfig']['lastError'] = $lastError;

        $this->saveRoom($room);
    }

    /**
     * Update initial Exchange sync status for a room.
     */
    public function updateExchangeInitialSyncStatus(string $roomId, string $status, ?string $error): void {
        $room = $this->getRoom($roomId);
        if ($room === null || $room['exchangeConfig'] === null) {
            return;
        }

        $room['exchangeConfig']['initialSyncStatus'] = $status;
        $room['exchangeConfig']['initialSyncError'] = $error;

        $this->saveRoom($room);
    }

    /**
     * Update webhook subscription state fields for a room.
     */
    public function updateWebhookState(
        string $roomId,
        ?string $subscriptionId,
        ?string $expiresAt,
        ?string $clientState,
    ): void {
        $room = $this->getRoom($roomId);
        if ($room === null || $room['exchangeConfig'] === null) {
            return;
        }

        $oldSubscriptionId = $room['exchangeConfig']['webhookSubscriptionId'] ?? null;

        $room['exchangeConfig']['webhookSubscriptionId'] = $subscriptionId;
        $room['exchangeConfig']['webhookExpiresAt'] = $expiresAt;
        if ($clientState !== null) {
            $room['exchangeConfig']['webhookClientState'] = $clientState;
        }

        $this->saveRoom($room);
        $this->updateSubscriptionLookup($roomId, $oldSubscriptionId, $subscriptionId);
    }

    /**
     * Look up a room ID by webhook subscription ID (O(1) lookup).
     */
    public function getRoomIdBySubscriptionId(string $subscriptionId): ?string {
        $map = $this->getSubscriptionLookup();
        return $map[$subscriptionId] ?? null;
    }

    private function getSubscriptionLookup(): array {
        $json = $this->appConfig->getValueString(Application::APP_ID, 'webhook_subscriptions', '{}');
        return json_decode($json, true) ?: [];
    }

    private function updateSubscriptionLookup(string $roomId, ?string $oldId, ?string $newId): void {
        $map = $this->getSubscriptionLookup();

        if ($oldId !== null) {
            unset($map[$oldId]);
        }
        if ($newId !== null) {
            $map[$newId] = $roomId;
        }

        $this->appConfig->setValueString(
            Application::APP_ID,
            'webhook_subscriptions',
            json_encode($map),
        );
    }

    /**
     * Build a LOCATION string from room fields.
     * Format: "Street, PostalCode City (Building, Room Nr)"
     * Optimized for iOS/macOS Maps geocoding (street + postal code + city first).
     *
     * Address is stored as "Building, Street, PostalCode, City".
     *
     * The text is stored in events every attendee sees, so it is content in
     * the fail-over language, English, like a room name: it does not follow
     * the language of whoever saved the room or booked it.
     */
    public function buildRoomLocation(array $room): string {
        $address = trim($room['address'] ?? '');
        $roomNumber = trim($room['roomNumber'] ?? '');

        // Parse address parts: "Building, Street, PostalCode, City"
        $parts = array_map('trim', explode(',', $address));
        $building = '';
        $street = '';
        $postalCode = '';
        $city = '';

        if (count($parts) >= 4) {
            $building = $parts[0];
            $street = $parts[1];
            $postalCode = $parts[2];
            $city = implode(', ', array_slice($parts, 3));
        } elseif (count($parts) === 3) {
            $building = $parts[0];
            $street = $parts[1];
            // Detect if 3rd part is a postal code (NL "3584 CS" or DE "01324") or a city
            if (preg_match('/^\d{4,5}(\s*[A-Z]{2})?$/i', $parts[2])) {
                $postalCode = $parts[2];
            } else {
                $city = $parts[2];
            }
        } elseif (count($parts) === 2) {
            $building = $parts[0];
            $street = $parts[1];
        } elseif (count($parts) === 1 && $parts[0] !== '') {
            $street = $parts[0];
        }

        // Build geocodable address: "Street, PostalCode City"
        $geocodable = $street;
        $cityPart = trim($postalCode . ' ' . $city);
        if ($geocodable !== '' && $cityPart !== '') {
            $geocodable .= ', ' . $cityPart;
        } elseif ($cityPart !== '') {
            $geocodable = $cityPart;
        }

        // Build detail: "(Building, Room Nr)"
        $detailParts = [];
        if ($building !== '') {
            $detailParts[] = $building;
        }
        if ($roomNumber !== '') {
            $detailParts[] = 'Room ' . $roomNumber;
        }
        $detail = implode(', ', $detailParts);

        // Combine: "Street, PostalCode City (Building, Room Nr)"
        if ($geocodable !== '' && $detail !== '') {
            return $geocodable . ' (' . $detail . ')';
        }
        if ($geocodable !== '') {
            return $geocodable;
        }
        if ($detail !== '') {
            return $room['name'] . ' (' . $detail . ')';
        }

        return $room['name'];
    }

    /**
     * Strip mailto: prefix from an email string
     */
    public static function stripMailto(string $email): string {
        if (str_starts_with(strtolower($email), 'mailto:')) {
            return substr($email, 7);
        }
        return $email;
    }

    /**
     * Generate a URL-safe slug from a name.
     *
     * Shared canonical implementation (also used by RoomGroupService and
     * ImportExportService, so import-matching stays consistent). German
     * umlauts and ß are transliterated (ä→ae, ö→oe, ü→ue, ß→ss) rather than
     * stripped, so "Küche" becomes "kueche" not "kche" (issue #18).
     */
    public static function generateSlug(string $name, string $fallback = 'room'): string {
        $slug = mb_strtolower(trim($name), 'UTF-8');

        // Transliterate German special characters before ASCII stripping.
        $slug = strtr($slug, [
            'ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss',
        ]);

        $slug = preg_replace('/[^a-z0-9\s-]/', '', $slug);
        $slug = preg_replace('/[\s-]+/', '-', $slug);
        $slug = trim($slug, '-');

        return $slug ?: $fallback;
    }
}
