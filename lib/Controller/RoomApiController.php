<?php

declare(strict_types=1);

namespace OCA\RoomVox\Controller;

use OCA\RoomVox\AuditLog\AuditLogger;
use OCA\RoomVox\BackgroundJob\InitialExchangeSyncJob;
use OCA\RoomVox\Exception\EmailAlreadyUsedException;
use OCA\RoomVox\Service\CalDAVService;
use OCA\RoomVox\Service\ImportExportService;
use OCA\RoomVox\Service\MailService;
use OCA\RoomVox\Service\PermissionService;
use OCA\RoomVox\Service\RoomService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\BackgroundJob\IJobList;
use OCP\Calendar\Room\IManager as IRoomManager;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

class RoomApiController extends Controller {
    public function __construct(
        string $appName,
        IRequest $request,
        private RoomService $roomService,
        private PermissionService $permissionService,
        private CalDAVService $calDAVService,
        private MailService $mailService,
        private ImportExportService $importExportService,
        private IRoomManager $roomManager,
        private IUserSession $userSession,
        private IUserManager $userManager,
        private IGroupManager $groupManager,
        private IJobList $jobList,
        private IURLGenerator $urlGenerator,
        private LoggerInterface $logger,
        private IL10N $l10n,
        private AuditLogger $auditLogger,
    ) {
        parent::__construct($appName, $request);
    }

    /**
     * List all rooms with user's permissions
     */
    #[NoAdminRequired]
    public function index(): JSONResponse {
        $userId = $this->getCurrentUserId();
        if ($userId === null) {
            return new JSONResponse(['error' => $this->l10n->t('Not authenticated')], 401);
        }

        $rooms = $this->roomService->getAllRooms();
        $isAdmin = $this->groupManager->isAdmin($userId);

        // Add permission info for each room
        $sanitized = array_map(function ($room) use ($userId, $isAdmin) {
            // Strip SMTP passwords from response
            if (!empty($room['smtpConfig']['password'])) {
                $room['smtpConfig']['password'] = '***';
            }

            // Never expose the raw feed secret in list responses (viewers can
            // reach this). The subscribe URL is only handed out via show()/feed().
            $room['feedEnabled'] = !empty($room['feedEnabled']);
            unset($room['feedSecret']);

            // Add permission flags for this user
            $room['canView'] = $isAdmin || $this->permissionService->canView($userId, $room['id']);
            $room['canBook'] = $isAdmin || $this->permissionService->canBook($userId, $room['id']);
            $room['canManage'] = $isAdmin || $this->permissionService->canManage($userId, $room['id']);

            return $room;
        }, array_values($rooms));

        // Filter to only rooms user can at least view
        $sanitized = array_filter($sanitized, fn($r) => $r['canView']);

        return new JSONResponse(array_values($sanitized));
    }

    /**
     * Get all bookings across all rooms (or filtered by room)
     */
    #[NoAdminRequired]
    public function allBookings(): JSONResponse {
        $userId = $this->getCurrentUserId();
        if ($userId === null) {
            return new JSONResponse(['error' => $this->l10n->t('Not authenticated')], 401);
        }

        $roomId = $this->request->getParam('room');
        $status = $this->request->getParam('status', 'all');
        $from = $this->request->getParam('from');
        $to = $this->request->getParam('to');
        // scope=view (default): all rooms the user can view. scope=manage:
        // only rooms the user can manage — used by the manager Bookings
        // tab in PersonalSettings so managers don't see view-only rooms.
        $scope = $this->request->getParam('scope', 'view');

        // Get all rooms the user can view (for availability/booking display)
        $rooms = $this->roomService->getAllRooms();
        $isAdmin = $this->groupManager->isAdmin($userId);

        if (!$isAdmin) {
            $rooms = array_filter($rooms, function ($room) use ($userId, $scope) {
                if ($scope === 'manage') {
                    return $this->permissionService->canManage($userId, $room['id']);
                }
                return $this->permissionService->canView($userId, $room['id']);
            });
        }

        // Filter to specific room if requested
        if ($roomId !== null && $roomId !== '') {
            $rooms = array_filter($rooms, fn($r) => $r['id'] === $roomId);
        }

        $allBookings = [];
        $stats = [
            'today' => 0,
            'pending' => 0,
            'thisWeek' => 0,
        ];

        $today = new \DateTimeImmutable('today');
        $tomorrow = new \DateTimeImmutable('tomorrow');
        $weekStart = new \DateTimeImmutable('monday this week');
        $weekEnd = new \DateTimeImmutable('sunday this week 23:59:59');

        foreach ($rooms as $room) {
            $bookings = $this->calDAVService->getBookings($room['userId'], $from, $to);

            foreach ($bookings as $booking) {
                $booking['roomId'] = $room['id'];
                $booking['roomName'] = $room['name'];
                $booking['roomLocation'] = $this->roomService->buildRoomLocation($room);

                // Apply status filter
                $partstat = $booking['partstat'] ?? '';
                if ($status === 'pending' && $partstat !== 'TENTATIVE') {
                    continue;
                }
                if ($status === 'accepted' && $partstat !== 'ACCEPTED') {
                    continue;
                }
                if ($status === 'declined' && $partstat !== 'DECLINED') {
                    continue;
                }

                // Calculate stats
                $dtstart = isset($booking['dtstart']) ? new \DateTimeImmutable($booking['dtstart']) : null;
                if ($dtstart !== null) {
                    if ($dtstart >= $today && $dtstart < $tomorrow) {
                        $stats['today']++;
                    }
                    if ($dtstart >= $weekStart && $dtstart <= $weekEnd) {
                        $stats['thisWeek']++;
                    }
                }
                if ($partstat === 'TENTATIVE') {
                    $stats['pending']++;
                }

                $allBookings[] = $booking;
            }
        }

        // Sort by date
        usort($allBookings, function ($a, $b) {
            return ($a['dtstart'] ?? '') <=> ($b['dtstart'] ?? '');
        });

        return new JSONResponse([
            'bookings' => $allBookings,
            'stats' => $stats,
        ]);
    }

    /**
     * Get a single room
     */
    public function show(string $id): JSONResponse {
        $userId = $this->getCurrentUserId();
        if ($userId === null) {
            return new JSONResponse(['error' => $this->l10n->t('Not authenticated')], 401);
        }

        $room = $this->roomService->getRoom($id);
        if ($room === null) {
            return new JSONResponse(['error' => $this->l10n->t('Room not found')], 404);
        }

        if (!$this->groupManager->isAdmin($userId) && !$this->permissionService->canManage($userId, $id)) {
            return new JSONResponse(['error' => $this->l10n->t('Forbidden')], 403);
        }

        if (!empty($room['smtpConfig']['password'])) {
            $room['smtpConfig']['password'] = '***';
        }

        // Expose a ready-made feed URL (secret embedded) instead of the raw
        // secret, and only while the feed is enabled.
        $room['feedUrl'] = (!empty($room['feedEnabled']) && !empty($room['feedSecret']))
            ? $this->buildFeedUrl($room['id'], $room['feedSecret'])
            : null;
        unset($room['feedSecret']);

        return new JSONResponse($room);
    }

    /**
     * Create a new room (admin only)
     */
    public function create(): JSONResponse {
        $userId = $this->getCurrentUserId();
        if ($userId === null || !$this->groupManager->isAdmin($userId)) {
            return new JSONResponse(['error' => $this->l10n->t('Administrator privileges required')], 403);
        }

        $data = [
            'name' => $this->request->getParam('name', ''),
            'email' => $this->request->getParam('email', ''),
            'description' => $this->request->getParam('description', ''),
            'responsibleContact' => $this->request->getParam('responsibleContact', ''),
            'capacity' => $this->request->getParam('capacity', 0),
            'roomNumber' => $this->request->getParam('roomNumber', ''),
            'floor' => $this->request->getParam('floor', ''),
            'roomType' => $this->request->getParam('roomType', 'meeting-room'),
            'address' => $this->request->getParam('address', ''),
            'facilities' => $this->request->getParam('facilities', []),
            'autoAccept' => $this->request->getParam('autoAccept', false),
            'groupId' => $this->request->getParam('groupId', null),
            'smtpConfig' => $this->request->getParam('smtpConfig', null),
            'availabilityRules' => $this->request->getParam('availabilityRules', null),
            'maxBookingHorizon' => $this->request->getParam('maxBookingHorizon', 0),
        ];

        if (empty($data['name'])) {
            return new JSONResponse(['error' => $this->l10n->t('Room name is required')], 400);
        }

        try {
            // 1+2. Create the room and its CalDAV calendar, or neither
            $room = $this->roomService->createRoomWithCalendar($data, $this->calDAVService);

            // 3. Initialize empty permissions
            $this->permissionService->setPermissions($room['id'], [
                'viewers' => [],
                'bookers' => [],
                'managers' => [],
            ]);

            // 4. Publish VAVAILABILITY if availability rules are set
            if (!empty($room['availabilityRules']['enabled'])) {
                $this->calDAVService->publishAvailability($room['userId'], $room);
            }

            // 5. Sync room cache so it appears in calendar apps immediately
            $this->syncRoomCache();

            if (!empty($room['smtpConfig']['password'])) {
                $room['smtpConfig']['password'] = '***';
            }

            return new JSONResponse($room, 201);
        } catch (EmailAlreadyUsedException $e) {
            // 409 rather than 500: the request is well formed, the address is
            // simply taken. The frontend turns this into a field-level error.
            return new JSONResponse([
                'error' => $this->l10n->t('Email address already in use'),
                'conflictingRoomId' => $e->getConflictingRoomId(),
            ], 409);
        } catch (\Exception $e) {
            $this->logger->error("Failed to create room: " . $e->getMessage());
            // TRANSLATORS Error; %s is a technical message from the server, often in English
            return new JSONResponse(['error' => $this->l10n->t('Failed to create room: %s', [$e->getMessage()])], 500);
        }
    }

    /**
     * Update a room (admin or manager)
     */
    public function update(string $id): JSONResponse {
        $userId = $this->getCurrentUserId();
        if ($userId === null) {
            return new JSONResponse(['error' => $this->l10n->t('Not authenticated')], 401);
        }

        if (!$this->groupManager->isAdmin($userId) && !$this->permissionService->canManage($userId, $id)) {
            return new JSONResponse(['error' => $this->l10n->t('Forbidden')], 403);
        }

        $data = [];
        $updatableFields = ['name', 'email', 'description', 'responsibleContact', 'capacity', 'roomNumber', 'floor', 'roomType', 'address', 'facilities', 'autoAccept', 'active', 'smtpConfig', 'exchangeConfig', 'groupId', 'availabilityRules', 'maxBookingHorizon'];
        // Fields that can be explicitly set to null (e.g. removing a room from a group)
        $nullableFields = ['groupId'];
        $params = $this->request->getParams();

        foreach ($updatableFields as $field) {
            $value = $this->request->getParam($field);
            if ($value !== null) {
                $data[$field] = $value;
            } elseif (in_array($field, $nullableFields, true) && array_key_exists($field, $params)) {
                $data[$field] = null;
            }
        }

        try {
            // Capture existing Exchange config before update (for initial sync detection)
            $existingRoom = $this->roomService->getRoom($id);
            $oldConfig = $existingRoom['exchangeConfig'] ?? null;

            $room = $this->roomService->updateRoom($id, $data);
            if ($room === null) {
                return new JSONResponse(['error' => $this->l10n->t('Room not found')], 404);
            }

            // Publish/remove VAVAILABILITY when availability rules change
            if (array_key_exists('availabilityRules', $data)) {
                $this->calDAVService->publishAvailability($room['userId'], $room);
            }

            // Trigger initial Exchange sync if newly linked or email changed
            $newConfig = $room['exchangeConfig'] ?? null;
            $wasEnabled = !empty($oldConfig['resourceEmail']) && ($oldConfig['syncEnabled'] ?? false);
            $isEnabled = !empty($newConfig['resourceEmail']) && ($newConfig['syncEnabled'] ?? false);
            $emailChanged = ($oldConfig['resourceEmail'] ?? '') !== ($newConfig['resourceEmail'] ?? '');

            if ($isEnabled && (!$wasEnabled || $emailChanged)) {
                $this->roomService->updateExchangeInitialSyncStatus($id, 'pending', null);
                $this->jobList->add(InitialExchangeSyncJob::class, ['roomId' => $id]);
            }

            // Sync room cache
            $this->syncRoomCache();

            if (!empty($room['smtpConfig']['password'])) {
                $room['smtpConfig']['password'] = '***';
            }

            return new JSONResponse($room);
        } catch (EmailAlreadyUsedException $e) {
            return new JSONResponse([
                'error' => $this->l10n->t('Email address already in use'),
                'conflictingRoomId' => $e->getConflictingRoomId(),
            ], 409);
        } catch (\Exception $e) {
            $this->logger->error("Failed to update room {$id}: " . $e->getMessage());
            return new JSONResponse(['error' => $this->l10n->t('Failed to update room')], 500);
        }
    }

    /**
     * Manage a room's external iCal feed (admin or room manager).
     *
     * Body param `action`:
     *   - "enable"/"rotate": (re)generate the secret and enable the feed.
     *     Rotating invalidates any previously shared URL.
     *   - "disable": turn the feed off and clear the secret.
     *
     * Returns the current feed state, including the absolute subscribe URL
     * (only present while the feed is enabled).
     */
    public function feed(string $id): JSONResponse {
        $userId = $this->getCurrentUserId();
        if ($userId === null) {
            return new JSONResponse(['error' => $this->l10n->t('Not authenticated')], 401);
        }

        if (!$this->groupManager->isAdmin($userId) && !$this->permissionService->canManage($userId, $id)) {
            return new JSONResponse(['error' => $this->l10n->t('Forbidden')], 403);
        }

        if ($this->roomService->getRoom($id) === null) {
            return new JSONResponse(['error' => $this->l10n->t('Room not found')], 404);
        }

        $action = (string)$this->request->getParam('action', 'rotate');

        if ($action === 'disable') {
            $this->roomService->disableFeed($id);
            return new JSONResponse(['feedEnabled' => false, 'feedUrl' => null]);
        }

        if ($action !== 'enable' && $action !== 'rotate') {
            return new JSONResponse(['error' => 'Invalid action. Use: enable, rotate, or disable'], 400);
        }

        $secret = $this->roomService->rotateFeedSecret($id);
        if ($secret === null) {
            return new JSONResponse(['error' => $this->l10n->t('Room not found')], 404);
        }

        return new JSONResponse([
            'feedEnabled' => true,
            'feedUrl' => $this->buildFeedUrl($id, $secret),
        ]);
    }

    /**
     * Absolute subscribe URL for a room's feed secret.
     */
    private function buildFeedUrl(string $roomId, string $secret): string {
        return $this->urlGenerator->linkToRouteAbsolute('roomvox.public_api.room_feed', [
            'id' => $roomId,
            'secret' => $secret,
        ]);
    }

    /**
     * Delete a room (admin only)
     */
    public function destroy(string $id): JSONResponse {
        $userId = $this->getCurrentUserId();
        if ($userId === null || !$this->groupManager->isAdmin($userId)) {
            return new JSONResponse(['error' => $this->l10n->t('Administrator privileges required')], 403);
        }

        $room = $this->roomService->getRoom($id);
        if ($room === null) {
            return new JSONResponse(['error' => $this->l10n->t('Room not found')], 404);
        }

        try {
            // Delete calendar first
            $this->calDAVService->deleteCalendar($room['userId']);
        } catch (\Exception $e) {
            $this->logger->warning("Failed to delete calendar for room {$id}: " . $e->getMessage());
        }

        // Delete permissions
        $this->permissionService->deletePermissions($id);

        // Delete room config
        $this->roomService->deleteRoom($id);
        $this->auditLogger->log('roomvox.room.deleted', 'Room %s was deleted', ['roomId' => $id]);

        // Sync room cache
        $this->syncRoomCache();

        return new JSONResponse(['status' => 'ok']);
    }

    /**
     * Get permissions for a room
     */
    public function getPermissions(string $id): JSONResponse {
        $userId = $this->getCurrentUserId();
        if ($userId === null) {
            return new JSONResponse(['error' => $this->l10n->t('Not authenticated')], 401);
        }

        if (!$this->groupManager->isAdmin($userId) && !$this->permissionService->canManage($userId, $id)) {
            return new JSONResponse(['error' => $this->l10n->t('Forbidden')], 403);
        }

        $permissions = $this->permissionService->getPermissions($id);
        return new JSONResponse($permissions);
    }

    /**
     * Set permissions for a room
     */
    public function setPermissions(string $id): JSONResponse {
        $userId = $this->getCurrentUserId();
        if ($userId === null) {
            return new JSONResponse(['error' => $this->l10n->t('Not authenticated')], 401);
        }

        if (!$this->groupManager->isAdmin($userId) && !$this->permissionService->canManage($userId, $id)) {
            return new JSONResponse(['error' => $this->l10n->t('Forbidden')], 403);
        }

        $permissions = [
            'viewers' => $this->request->getParam('viewers', []),
            'bookers' => $this->request->getParam('bookers', []),
            'managers' => $this->request->getParam('managers', []),
        ];

        $this->permissionService->setPermissions($id, $permissions);
        $this->auditLogger->log('roomvox.room_permissions.updated', 'Permissions of room %s were updated', ['roomId' => $id]);
        $this->syncRoomCache();

        return new JSONResponse(['status' => 'ok']);
    }

    /**
     * Search groups for the permission editor.
     * Only groups are supported because NC Calendar's room visibility
     * filtering (group_restrictions) is group-based.
     */
    public function searchSharees(): JSONResponse {
        $search = $this->request->getParam('search', '');
        $results = [];
        $seen = [];

        // Search groups only
        $groups = $this->groupManager->search($search, 25);
        foreach ($groups as $group) {
            $gid = $group->getGID();
            $seen[$gid] = true;
            $results[] = [
                'type' => 'group',
                'id' => $gid,
                'label' => $group->getDisplayName(),
            ];
        }

        // Exact group-ID fallback, mirroring Nextcloud's own sharee search
        // (OC\Collaboration\Collaborators\GroupPlugin). Backends are free to
        // match search terms against a display attribute rather than the
        // Nextcloud group ID — user_ldap searches the LDAP group display name
        // attribute — so a group whose ID differs from that attribute is
        // invisible to search() while get() still resolves it.
        if ($search !== '' && !isset($seen[$search])) {
            $exact = $this->groupManager->get($search);
            if ($exact !== null) {
                $results[] = [
                    'type' => 'group',
                    'id' => $exact->getGID(),
                    'label' => $exact->getDisplayName(),
                ];
            }
        }

        // A search that finds nothing at all is the symptom an admin sees when
        // a group backend is registered but inactive: user_ldap only enables
        // its group backend when both the group filter and the group-member
        // association attribute are configured, and returns an empty list
        // without logging anything. Leave a trace so that is diagnosable.
        if ($results === [] && $search !== '') {
            $this->logger->debug(
                'RoomVox group search returned no results for "{search}". If groups from an external backend (e.g. LDAP) are expected, verify that the backend is active and that its group filter and group-member association attribute are configured.',
                ['search' => $search, 'app' => 'roomvox'],
            );
        }

        return new JSONResponse($results);
    }

    /**
     * Export all rooms as CSV
     */
    #[NoCSRFRequired]
    public function exportRooms(): DataDownloadResponse|JSONResponse {
        $userId = $this->getCurrentUserId();
        if ($userId === null || !$this->groupManager->isAdmin($userId)) {
            return new JSONResponse(['error' => $this->l10n->t('Administrator privileges required')], 403);
        }

        $csv = $this->importExportService->exportCsv();
        $filename = 'roomvox-rooms-' . date('Ymd') . '.csv';

        return new DataDownloadResponse($csv, $filename, 'text/csv');
    }

    /**
     * Download a sample CSV file with headers and example data
     */
    #[NoCSRFRequired]
    public function sampleCsv(): DataDownloadResponse {
        $csv = $this->importExportService->sampleCsv();
        return new DataDownloadResponse($csv, 'roomvox-sample.csv', 'text/csv');
    }

    /**
     * Preview CSV import (parse and validate, no changes)
     */
    public function importPreview(): JSONResponse {
        $userId = $this->getCurrentUserId();
        if ($userId === null || !$this->groupManager->isAdmin($userId)) {
            return new JSONResponse(['error' => $this->l10n->t('Administrator privileges required')], 403);
        }

        $file = $this->request->getUploadedFile('file');
        if ($file === null || !isset($file['tmp_name'])) {
            // TRANSLATORS Error in the CSV import: no file was received
            return new JSONResponse(['error' => $this->l10n->t('No file uploaded')], 400);
        }

        // Limit file size to 5MB
        if (filesize($file['tmp_name']) > 5 * 1024 * 1024) {
            return new JSONResponse(['error' => $this->l10n->t('File too large (max 5MB)')], 413);
        }

        $csvContent = file_get_contents($file['tmp_name']);
        if ($csvContent === false || $csvContent === '') {
            return new JSONResponse(['error' => $this->l10n->t('Empty or unreadable file')], 400);
        }

        // Strip UTF-8 BOM if present
        if (str_starts_with($csvContent, "\xEF\xBB\xBF")) {
            $csvContent = substr($csvContent, 3);
        }

        try {
            $preview = $this->importExportService->parseCsv($csvContent);
            return new JSONResponse($preview);
        } catch (\Exception $e) {
            // TRANSLATORS Error in the CSV import; %s is a technical message, often in English. CSV is a file format
            return new JSONResponse(['error' => $this->l10n->t('Failed to parse CSV: %s', [$e->getMessage()])], 400);
        }
    }

    /**
     * Execute CSV import
     */
    public function importRooms(): JSONResponse {
        $userId = $this->getCurrentUserId();
        if ($userId === null || !$this->groupManager->isAdmin($userId)) {
            return new JSONResponse(['error' => $this->l10n->t('Administrator privileges required')], 403);
        }

        $file = $this->request->getUploadedFile('file');
        if ($file === null || !isset($file['tmp_name'])) {
            return new JSONResponse(['error' => $this->l10n->t('No file uploaded')], 400);
        }

        // Limit file size to 5MB
        if (filesize($file['tmp_name']) > 5 * 1024 * 1024) {
            return new JSONResponse(['error' => $this->l10n->t('File too large (max 5MB)')], 413);
        }

        $mode = $this->request->getParam('mode', 'create');
        if (!in_array($mode, ['create', 'update'])) {
            return new JSONResponse(['error' => 'Invalid mode. Use "create" or "update"'], 400);
        }

        $enableExchangeSync = (bool)$this->request->getParam('enableExchangeSync', false);

        $csvContent = file_get_contents($file['tmp_name']);
        if ($csvContent === false || $csvContent === '') {
            return new JSONResponse(['error' => $this->l10n->t('Empty or unreadable file')], 400);
        }

        // Strip UTF-8 BOM
        if (str_starts_with($csvContent, "\xEF\xBB\xBF")) {
            $csvContent = substr($csvContent, 3);
        }

        try {
            $result = $this->importExportService->importCsv(
                $csvContent,
                $mode,
                $this->calDAVService,
                $this->permissionService,
                $enableExchangeSync
            );

            // Sync room cache so new rooms appear immediately
            if ($result['created'] > 0 || $result['updated'] > 0) {
                $this->syncRoomCache();
            }

            $this->logger->info("Room import completed: {$result['created']} created, {$result['updated']} updated, {$result['skipped']} skipped");

            return new JSONResponse($result);
        } catch (\Exception $e) {
            $this->logger->error("Room import failed: " . $e->getMessage());
            // TRANSLATORS Error in the CSV import; %s is a technical message, often in English
            return new JSONResponse(['error' => $this->l10n->t('Import failed: %s', [$e->getMessage()])], 500);
        }
    }

    /**
     * Debug endpoint to check what rooms are registered with Nextcloud's room manager.
     * This shows exactly what Calendar sees when searching for rooms.
     */
    #[NoCSRFRequired]
    public function debug(): JSONResponse {
        $userId = $this->getCurrentUserId();
        if ($userId === null || !$this->groupManager->isAdmin($userId)) {
            return new JSONResponse(['error' => $this->l10n->t('Administrator privileges required')], 403);
        }

        $result = [
            'backends' => [],
            'rooms' => [],
            'raw_rooms' => [],
        ];

        // List all registered backends and their rooms
        $backends = $this->roomManager->getBackends();
        foreach ($backends as $backend) {
            $backendId = $backend->getBackendIdentifier();
            $result['backends'][] = $backendId;

            // Get rooms from each backend
            try {
                $rooms = $backend->getAllRooms();
                foreach ($rooms as $room) {
                    $result['rooms'][] = [
                        'id' => $room->getId(),
                        'displayName' => $room->getDisplayName(),
                        'email' => $room->getEMail(),
                        'backend' => $backendId,
                        'groupRestrictions' => $room->getGroupRestrictions(),
                    ];
                }
            } catch (\Exception $e) {
                $result['rooms'][] = [
                    'error' => "Failed to get rooms from {$backendId}: " . $e->getMessage(),
                ];
            }
        }

        // Get raw rooms from our service for comparison
        $rawRooms = $this->roomService->getAllRooms();
        foreach ($rawRooms as $room) {
            $result['raw_rooms'][] = [
                'id' => $room['id'],
                'name' => $room['name'],
                'email' => $room['email'] ?? '',
                'active' => $room['active'] ?? true,
            ];
        }

        return new JSONResponse($result);
    }

    /**
     * Trigger room cache sync so rooms appear immediately in calendar apps
     */
    private function syncRoomCache(): void {
        try {
            $this->roomManager->update();
        } catch (\Exception $e) {
            $this->logger->warning('Failed to sync room cache: ' . $e->getMessage());
        }
    }

    private function getCurrentUserId(): ?string {
        $user = $this->userSession->getUser();
        return $user?->getUID();
    }
}
