<?php

declare(strict_types=1);

namespace OCA\RoomVox\Dav;

use OCA\RoomVox\Service\CalDAVService;
use OCA\RoomVox\Service\Exchange\ExchangeSyncService;
use OCA\RoomVox\Service\MailService;
use OCA\RoomVox\Service\PermissionService;
use OCA\RoomVox\Service\RoomService;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;
use Sabre\DAV\Server;
use Sabre\DAV\ServerPlugin;
use Sabre\VObject\ITip;

/**
 * CalDAV Scheduling Plugin for Room Booking.
 *
 * Runs BEFORE Sabre's scheduleLocalDelivery (priority 99 < 100) to fully
 * handle iTIP messages for room principals. This is necessary because
 * Sabre/NC's scheduling cannot resolve our room principals via
 * getPrincipalByUri (the AbstractPrincipalBackend::findByUri requires an
 * active user session which is not available during scheduling).
 *
 * For room principals, this plugin:
 * - Delivers the event to the room calendar directly via CalDavBackend
 * - Sets the correct PARTSTAT (ACCEPTED/TENTATIVE/DECLINED)
 * - Sets scheduleStatus to '1.2' (delivered) or error codes
 * - Returns false to stop Sabre from attempting (and failing) delivery
 */
class SchedulingPlugin extends ServerPlugin {
    /** Upper bound on future occurrences checked per booking */
    private const MAX_CHECKED_OCCURRENCES = 1000;

    private ?Server $server = null;

    /** @var array<string, string> room email → PARTSTAT set during this request */
    private array $scheduledPartstats = [];

    /** @var array<string> room emails cancelled in this request (prevent LOCATION re-add) */
    private array $cancelledRoomEmails = [];

    /** @var array<string, array>|null Cached email → room map (built once per request) */
    private ?array $roomsByEmail = null;

    /** Re-entrancy guard for fixOrganizerEvent (node->put triggers afterWriteContent again) */
    private bool $isFixing = false;

    public function __construct(
        private RoomService $roomService,
        private PermissionService $permissionService,
        private CalDAVService $calDAVService,
        private MailService $mailService,
        private ExchangeSyncService $exchangeSyncService,
        private IUserManager $userManager,
        private LoggerInterface $logger,
    ) {
    }

    public function initialize(Server $server): void {
        $this->server = $server;

        // Run BEFORE Sabre's scheduleLocalDelivery (priority 99 < 100).
        // For room principals we handle delivery ourselves and return false
        // to prevent Sabre from trying (which would fail with 3.7).
        $server->on('schedule', [$this, 'handleScheduleRequest'], 99);

        // After a calendar object is written, fix CUTYPE and LOCATION
        // in the organizer's event for room attendees that clients (iOS)
        // incorrectly sent as CUTYPE=INDIVIDUAL without LOCATION.
        $server->on('afterWriteContent', [$this, 'fixOrganizerEvent'], 200);
        $server->on('afterCreateFile', [$this, 'fixOrganizerEvent'], 200);
    }

    public function getPluginInfo(): array {
        return [
            'name' => 'roomvox-scheduling',
            'description' => 'Handles room booking scheduling via CalDAV',
        ];
    }

    public function getPluginName(): string {
        return 'roomvox-scheduling';
    }

    /**
     * Handle an incoming iTIP scheduling request.
     * Runs before Sabre's scheduleLocalDelivery. For room principals,
     * handles delivery and returns false to stop propagation.
     * For non-room recipients, returns void to let Sabre handle normally.
     */
    public function handleScheduleRequest(ITip\Message $message): ?bool {
        $recipient = $message->recipient;

        // Only process messages for room accounts
        if (!$this->roomService->isRoomPrincipal($recipient)) {
            $this->logger->debug("RoomVox: Passing through {$message->method} for non-room recipient {$recipient} (sender: {$message->sender})");
            return null; // Let Sabre handle non-room recipients
        }

        $roomId = $this->roomService->getRoomIdByPrincipal($recipient);
        if ($roomId === null) {
            return null;
        }

        $room = $this->roomService->getRoom($roomId);
        if ($room === null) {
            $this->logger->debug("RoomVox: Ignoring request for missing room {$roomId}");
            return null;
        }

        $method = strtoupper($message->method ?? '');
        $this->logger->info("RoomVox: Processing {$method} for room {$roomId} from {$message->sender}");

        match ($method) {
            'REQUEST' => $this->handleRequest($message, $room),
            'CANCEL' => $this->handleCancel($message, $room),
            default => null,
        };

        // Remember the PARTSTAT we set so fixOrganizerEvent can write it
        // back into the organizer's event (Sabre won't do this since we
        // return false to stop its scheduleLocalDelivery).
        $roomEmail = strtolower($room['email'] ?? '');
        if ($roomEmail !== '' && $message->message !== null) {
            $vEvent = $message->message->VEVENT ?? null;
            if ($vEvent !== null) {
                $eventUid = (string)($vEvent->UID ?? '');
                foreach ($vEvent->select('ATTENDEE') as $att) {
                    if (strtolower(RoomService::stripMailto((string)$att)) === $roomEmail) {
                        $ps = isset($att['PARTSTAT']) ? (string)$att['PARTSTAT'] : null;
                        if ($ps !== null) {
                            $this->scheduledPartstats[$roomEmail . '|' . $eventUid] = $ps;
                        }
                        break;
                    }
                }
            }
        }

        // Return false to stop event propagation — we've handled delivery,
        // so Sabre's scheduleLocalDelivery should NOT run for this message.
        return false;
    }

    /**
     * Handle a booking REQUEST (new booking or update)
     */
    private function handleRequest(ITip\Message $message, array $room): void {
        $senderId = $this->extractUserId($message->sender);
        $roomId = $room['id'];

        // 0. An inactive room takes no bookings. It used to be passed on to
        // Sabre's own delivery; now that inactive rooms stay known to
        // Nextcloud (so their calendars survive), RoomVox refuses them here.
        if (!($room['active'] ?? true)) {
            $this->logger->info("RoomVox: Booking declined for inactive room {$roomId}");
            $message->scheduleStatus = '3.7'; // Delivery refused
            $this->setPartstat($message, 'DECLINED');
            return;
        }

        // 1. Permission check
        $perms = $this->permissionService->getEffectivePermissions($roomId);
        $hasPermissions = !empty($perms['viewers']) || !empty($perms['bookers']) || !empty($perms['managers']);

        if ($hasPermissions) {
            if ($senderId === null) {
                // Sender could not be resolved to a NC user — deny when permissions are configured
                $this->logger->info("RoomVox: Booking denied for unknown sender {$message->sender} on room {$roomId} — could not resolve user");
                $message->scheduleStatus = '3.7'; // Delivery refused
                $this->setPartstat($message, 'DECLINED');
                try {
                    $this->mailService->sendPermissionDenied($room, $message);
                } catch (\Throwable $e) {
                    $this->logger->error("RoomVox: Failed to send permission denied email: " . $e->getMessage());
                }
                return;
            }
            if (!$this->permissionService->canBook($senderId, $roomId)) {
                $this->logger->info("RoomVox: Booking denied for {$senderId} on room {$roomId} — no permission");
                $message->scheduleStatus = '3.7'; // Delivery refused
                $this->setPartstat($message, 'DECLINED');
                try {
                    $this->mailService->sendPermissionDenied($room, $message);
                } catch (\Throwable $e) {
                    $this->logger->error("RoomVox: Failed to send permission denied email: " . $e->getMessage());
                }
                return;
            }
        }

        // 1b. Block bookings while initial Exchange sync is running
        $syncStatus = $room['exchangeConfig']['initialSyncStatus'] ?? null;
        if ($syncStatus !== null && $syncStatus !== 'completed') {
            $this->logger->info("RoomVox: Booking denied for room {$roomId} — initial Exchange sync in progress (status: {$syncStatus})");
            $message->scheduleStatus = '5.3'; // Temporary failure
            $this->setPartstat($message, 'DECLINED');
            try {
                $this->mailService->sendSyncInProgress($room, $message);
            } catch (\Throwable $e) {
                $this->logger->error("RoomVox: Failed to send sync-in-progress email: " . $e->getMessage());
            }
            return;
        }

        // 2. Extract event data (used by availability + conflict check)
        $vEvent = $this->extractVEvent($message);
        $dtStart = null;
        $dtEnd = null;
        $uid = '';
        if ($vEvent !== null) {
            $dtStart = $vEvent->DTSTART ? $vEvent->DTSTART->getDateTime() : null;
            $dtEnd = $vEvent->DTEND ? $vEvent->DTEND->getDateTime() : null;
            $uid = (string)($vEvent->UID ?? '');
        }

        // 2b. A room without a calendar cannot take the booking (issue #44).
        // Decline here rather than at the conflict check, whose mail would
        // tell the organizer the room is already booked.
        if ($this->calDAVService->getRoomCalendarId($room['userId']) === null) {
            $this->logger->error("RoomVox: room {$roomId} has no calendar; declining booking {$uid}");
            $message->scheduleStatus = '5.3'; // Temporary failure
            $this->setPartstat($message, 'DECLINED');
            return;
        }

        // A REQUEST that Sabre marks as not significant (same time, recurrence
        // and status, e.g. re-sent after another attendee replied) does not
        // change an existing booking. Keep the room's PARTSTAT and send no
        // mail; otherwise every attendee reply confirms the booking again
        // and resets an approved booking to TENTATIVE (issue #70).
        if (!$message->significantChange && $uid !== '') {
            $existingPartstat = $this->calDAVService->getBookingByUid($room['userId'], $uid)['partstat'] ?? null;
            if ($existingPartstat === 'ACCEPTED' || $existingPartstat === 'TENTATIVE') {
                $this->logger->info("RoomVox: Non-significant update of booking {$uid} for room {$roomId}; keeping {$existingPartstat}");
                $this->enrichRoomAttendee($message, $room);
                $this->setPartstat($message, $existingPartstat);
                $calendarData = $message->message ? $message->message->serialize() : null;
                if ($calendarData !== null && !$this->calDAVService->deliverToRoomCalendar($room['userId'], $calendarData)) {
                    $this->logger->error("RoomVox: Failed to deliver to room calendar for {$roomId}");
                    $message->scheduleStatus = '5.0'; // Delivery error
                    return;
                }
                $message->scheduleStatus = '1.2'; // Delivered successfully
                return;
            }
        }

        // Every occurrence of a recurring booking has to pass the checks below,
        // not just the first one: later dates could otherwise be double-booked
        // or fall outside the booking hours unnoticed (issue #46).
        $occurrences = ($vEvent !== null && $message->message !== null && $dtStart !== null && $dtEnd !== null)
            ? $this->occurrencesOf($message->message, $vEvent, $room)
            : [];

        // 3. Availability check
        $outsideHours = array_values(array_filter(
            $occurrences,
            fn (array $o) => !$this->isWithinAvailability($room, $o[0], $o[1]),
        ));
        if ($outsideHours !== []) {
            $this->logger->info("RoomVox: Booking outside availability hours for room {$roomId} (" . count($outsideHours) . ' of ' . count($occurrences) . ' occurrences)');
            $message->scheduleStatus = '3.7';
            $this->setPartstat($message, 'DECLINED');
            try {
                $this->mailService->sendAvailabilityViolation($room, $message, $this->listedDates($outsideHours, $vEvent));
            } catch (\Throwable $e) {
                $this->logger->error("RoomVox: Failed to send availability decline email: " . $e->getMessage());
            }
            return;
        }

        // 3b. Max booking horizon check
        if ($vEvent !== null && !$this->isWithinHorizon($room, $vEvent)) {
            $this->logger->info("RoomVox: Booking exceeds max horizon for room {$roomId}");
            $message->scheduleStatus = '3.7';
            $this->setPartstat($message, 'DECLINED');
            try {
                $this->mailService->sendHorizonExceeded($room, $message);
            } catch (\Throwable $e) {
                $this->logger->error("RoomVox: Failed to send horizon decline email: " . $e->getMessage());
            }
            return;
        }

        // 4. Conflict check. A series with a conflict on any date is declined
        // as a whole; the mail lists the dates so the organizer can add
        // exceptions and book again. Approving a series that silently
        // double-books some of its dates is worse.
        $conflicts = $this->calDAVService->findConflicts($room['userId'], $occurrences, $uid, $room);
        if ($conflicts !== []) {
            $this->logger->info("RoomVox: Booking conflict for room {$roomId} (uid={$uid}, " . count($conflicts) . ' of ' . count($occurrences) . ' occurrences)');
            $message->scheduleStatus = '3.0'; // Delivery failed (conflict)
            $this->setPartstat($message, 'DECLINED');

            try {
                $this->mailService->sendConflict($room, $message, $this->listedDates($conflicts, $vEvent));
            } catch (\Throwable $e) {
                $this->logger->error("RoomVox: Failed to send conflict email: " . $e->getMessage());
            }
            return;
        }

        // 5. Determine PARTSTAT based on auto-accept setting. A manager of the
        // room booking it themselves is accepted directly — requiring a manager
        // to approve their own booking is a pointless extra step (issue #23).
        if ($room['autoAccept'] ?? false) {
            $partstat = 'ACCEPTED';
            $this->logger->info("RoomVox: Auto-accepting booking for room {$roomId}");
        } elseif ($senderId !== null && $this->permissionService->canManage($senderId, $roomId)) {
            $partstat = 'ACCEPTED';
            $this->logger->info("RoomVox: Auto-accepting booking for room {$roomId} — organizer {$senderId} is a manager");
        } else {
            $partstat = 'TENTATIVE';
            $this->logger->info("RoomVox: Booking for room {$roomId} requires approval");
        }

        // 6. Fix room attendee metadata and add LOCATION
        $this->enrichRoomAttendee($message, $room);

        // 5. Set PARTSTAT on the message before delivery
        $this->setPartstat($message, $partstat);

        // 6. Deliver the event to the room calendar
        $calendarData = $message->message ? $message->message->serialize() : null;
        if ($calendarData !== null) {
            $delivered = $this->calDAVService->deliverToRoomCalendar($room['userId'], $calendarData);
            if (!$delivered) {
                $this->logger->error("RoomVox: Failed to deliver to room calendar for {$roomId}");
                $message->scheduleStatus = '5.0'; // Delivery error
                return;
            }
        }

        // 7. Set success status
        $message->scheduleStatus = '1.2'; // Delivered successfully

        // 7b. Push to Exchange (synchronous, fail-safe)
        try {
            if ($dtStart !== null && $dtEnd !== null) {
                $this->exchangeSyncService->pushBookingToExchange($room, $uid, [
                    // Missing: ExchangeSyncService supplies a translated title
                    'summary' => isset($vEvent->SUMMARY) ? (string)$vEvent->SUMMARY : null,
                    'start' => $dtStart,
                    'end' => $dtEnd,
                    'description' => (string)($vEvent->DESCRIPTION ?? ''),
                    'organizer' => $this->extractUserId($message->sender) ?? '',
                ]);
            }
        } catch (\Throwable $e) {
            $this->logger->error("RoomVox: Exchange push failed (non-blocking): " . $e->getMessage());
        }

        // 8. Send notifications
        try {
            if ($partstat === 'ACCEPTED') {
                $this->mailService->sendAccepted($room, $message);
            } else {
                $this->mailService->notifyManagers($room, $message);
            }
        } catch (\Throwable $e) {
            $this->logger->error("RoomVox: Failed to send notification email: " . $e->getMessage());
        }
    }

    /**
     * Handle a CANCEL (booking cancelled by organizer)
     */
    private function handleCancel(ITip\Message $message, array $room): void {
        $this->logger->info("RoomVox: Booking cancelled for room {$room['id']}");

        // Track cancelled room to prevent LOCATION-based re-add in fixOrganizerEvent
        $roomEmail = strtolower($room['email'] ?? '');
        if ($roomEmail !== '') {
            $this->cancelledRoomEmails[] = $roomEmail;
        }

        // Delete from room calendar + Exchange
        $vEvent = $this->extractVEvent($message);
        if ($vEvent !== null) {
            $uid = (string)($vEvent->UID ?? '');
            if ($uid !== '') {
                // Push delete to Exchange before removing locally (need iCal data for lookup)
                try {
                    $this->exchangeSyncService->deleteBookingFromExchange($room, $uid);
                } catch (\Throwable $e) {
                    $this->logger->error("RoomVox: Exchange delete failed (non-blocking): " . $e->getMessage());
                }

                $this->calDAVService->deleteFromRoomCalendar($room['userId'], $uid);
            }
        }

        $message->scheduleStatus = '1.2'; // Delivered

        try {
            $this->mailService->sendCancelled($room, $message);
        } catch (\Throwable $e) {
            $this->logger->error("RoomVox: Failed to send cancellation email: " . $e->getMessage());
        }
    }

    /**
     * Get a cached email → room lookup map (built once per request).
     * @return array<string, array> lowercase email → room data
     */
    private function getRoomsByEmail(): array {
        if ($this->roomsByEmail === null) {
            $this->roomsByEmail = [];
            foreach ($this->roomService->getAllRooms() as $room) {
                $email = strtolower($room['email'] ?? '');
                if ($email !== '') {
                    $this->roomsByEmail[$email] = $room;
                }
            }
        }
        return $this->roomsByEmail;
    }

    /**
     * After a calendar object is written, fix room attendees in the
     * organizer's event:
     * - iOS: CUTYPE=INDIVIDUAL → CUTYPE=ROOM, add LOCATION
     * - eM Client: LOCATION matches room name but no ATTENDEE → add room as ATTENDEE + deliver
     */
    public function fixOrganizerEvent(string $path): void {
        if ($this->isFixing) {
            return;
        }
        $this->isFixing = true;
        try {
            // Only process .ics files in calendar paths
            if (!str_ends_with($path, '.ics') || !str_contains($path, 'calendars/')) {
                return;
            }

            $node = $this->server->tree->getNodeForPath($path);
            if (!($node instanceof \Sabre\CalDAV\ICalendarObject)) {
                return;
            }

            $data = $node->get();
            if (is_resource($data)) {
                $data = stream_get_contents($data);
            }
            if (empty($data)) {
                return;
            }

            $vObject = \Sabre\VObject\Reader::read($data);
            $vEvent = $vObject->VEVENT ?? null;
            if ($vEvent === null) {
                return;
            }

            $changed = false;
            $roomEmails = [];
            /** @var array<string, array{id: string, userId: string}> email → room info for tracker */
            $currentRoomInfo = [];
            $attendees = $vEvent->select('ATTENDEE');
            $roomMap = $this->getRoomsByEmail(); // One cached lookup for all checks

            // 1. Fix existing room attendees: CUTYPE + PARTSTAT write-back.
            //    Declined rooms are collected and removed after the loop:
            //    removing inside it invalidates the iterator, which previously
            //    skipped every later room on a multi-room event (#22).
            /** @var list<\Sabre\VObject\Property> */
            $declinedAttendees = [];
            foreach ($attendees as $attendee) {
                $email = strtolower(RoomService::stripMailto((string)$attendee));
                $cutype = isset($attendee['CUTYPE']) ? (string)$attendee['CUTYPE'] : '';

                $matchedRoom = $roomMap[$email] ?? null;
                if ($matchedRoom !== null) {
                    $roomEmails[] = $email;
                    $currentRoomInfo[$email] = [
                        'id' => $matchedRoom['id'],
                        'userId' => $matchedRoom['userId'],
                    ];

                    if ($cutype !== 'ROOM') {
                        $attendee['CUTYPE'] = 'ROOM';
                        $changed = true;
                    }

                    // Write back PARTSTAT that was set during scheduling
                    // (Sabre won't do this because we handle delivery ourselves)
                    $uid = (string)($vEvent->UID ?? '');
                    $partstatKey = $email . '|' . $uid;
                    if (isset($this->scheduledPartstats[$partstatKey])) {
                        if ($this->scheduledPartstats[$partstatKey] === 'DECLINED') {
                            // Mark for removal so Room Finder shows it as available.
                            // Deferred until after the loop — see note above.
                            $declinedAttendees[] = $attendee;
                            $this->cancelledRoomEmails[] = $email;
                            // Remove from tracking arrays since this room is no longer an attendee
                            $roomEmails = array_filter($roomEmails, fn($e) => $e !== $email);
                            unset($currentRoomInfo[$email]);
                            $changed = true;
                            $this->logger->info("RoomVox: Removed declined room {$email} from organizer event {$path}");
                            continue;
                        }

                        $currentPartstat = isset($attendee['PARTSTAT']) ? (string)$attendee['PARTSTAT'] : '';
                        if ($currentPartstat !== $this->scheduledPartstats[$partstatKey]) {
                            $attendee['PARTSTAT'] = $this->scheduledPartstats[$partstatKey];
                            $changed = true;
                            $this->logger->info("RoomVox: Updated PARTSTAT to {$this->scheduledPartstats[$partstatKey]} for room {$email} in organizer event {$path}");
                        }
                    }
                }
            }

            // 1b. Apply the deferred removals of declined rooms. LOCATION is only
            //     cleared when no room attendee survives — on a two-room event a
            //     decline for one room must not wipe the other room's location.
            if ($declinedAttendees !== []) {
                foreach ($declinedAttendees as $declined) {
                    $vEvent->remove($declined);
                }
                if ($roomEmails === []) {
                    unset($vEvent->LOCATION);
                } else {
                    $survivor = $roomMap[reset($roomEmails)] ?? null;
                    if ($survivor !== null) {
                        $vEvent->LOCATION = $this->roomService->buildRoomLocation($survivor);
                    }
                }
            }

            // 2. Detect removed room attendees using X-ROOMVOX-ROOMS tracker.
            //    Format: "email|roomId|userId,email2|roomId2|userId2"
            //    All data needed for removal is stored in the property — no DB lookups.
            $uid = (string)($vEvent->UID ?? '');
            $previousRooms = (string)($vEvent->{'X-ROOMVOX-ROOMS'} ?? '');
            $removedRoomEmails = [];
            if ($uid !== '' && $previousRooms !== '') {
                $prevEntries = array_filter(explode(',', $previousRooms));
                foreach ($prevEntries as $entry) {
                    $parts = explode('|', trim($entry));
                    $prevEmail = strtolower($parts[0] ?? '');
                    $prevRoomId = $parts[1] ?? '';
                    $prevUserId = $parts[2] ?? '';
                    if ($prevEmail === '' || in_array($prevEmail, $roomEmails, true)) {
                        continue; // Still an attendee
                    }
                    if ($prevRoomId === '' || $prevUserId === '') {
                        continue; // Incomplete tracker data (legacy)
                    }
                    // This room was removed — delete booking directly using stored info
                    $this->logger->info("RoomVox: Room {$prevRoomId} removed as attendee from event {$uid} — deleting booking");
                    $removedRoom = $this->roomService->getRoom($prevRoomId);
                    if ($removedRoom !== null) {
                        try {
                            $this->exchangeSyncService->deleteBookingFromExchange($removedRoom, $uid);
                        } catch (\Throwable $e) {
                            $this->logger->error("RoomVox: Exchange delete failed (non-blocking): " . $e->getMessage());
                        }
                    }
                    $this->calDAVService->deleteFromRoomCalendar($prevUserId, $uid);
                    $removedRoomEmails[] = $prevEmail;
                }
            }

            // Update X-ROOMVOX-ROOMS tracker: store email|roomId|userId per room
            $trackerEntries = [];
            foreach ($currentRoomInfo as $email => $info) {
                $trackerEntries[] = $email . '|' . $info['id'] . '|' . $info['userId'];
            }
            $newRoomsValue = implode(',', $trackerEntries);
            if ($newRoomsValue !== $previousRooms) {
                if ($newRoomsValue !== '') {
                    $vEvent->{'X-ROOMVOX-ROOMS'} = $newRoomsValue;
                } elseif (isset($vEvent->{'X-ROOMVOX-ROOMS'})) {
                    unset($vEvent->{'X-ROOMVOX-ROOMS'});
                }
                $changed = true;
            }

            // 3. eM Client fix: LOCATION matches a room name but no room ATTENDEE
            //    → add the room as ATTENDEE and deliver to room calendar
            //    Skip if rooms were just removed (by CANCEL or attendee removal)
            if (empty($roomEmails) && empty($removedRoomEmails) && empty($this->cancelledRoomEmails)) {
                $location = strtolower(trim((string)($vEvent->LOCATION ?? '')));
                if ($location !== '') {
                    $matchedRoom = $this->findRoomByLocation($location);
                    if ($matchedRoom !== null) {
                        $roomEmail = $matchedRoom['email'];

                        // Add ORGANIZER if missing. eM Client omits ORGANIZER
                        // on single-organizer events; resolve it from the
                        // calendar owner's user account so we get a real
                        // mailto:<email> with CN, not a bare mailto:<uid>.
                        if (!isset($vEvent->ORGANIZER)) {
                            $pathParts = explode('/', $path);
                            // path = calendars/<user>/<calendar>/<uid>.ics
                            $calendarOwner = $pathParts[1] ?? null;
                            $organizerData = $calendarOwner !== null
                                ? $this->buildOrganizerFromCalendarOwner($calendarOwner)
                                : null;
                            if ($organizerData !== null) {
                                $params = $organizerData['cn'] !== null
                                    ? ['CN' => $organizerData['cn']]
                                    : [];
                                $vEvent->add('ORGANIZER', 'mailto:' . $organizerData['email'], $params);
                            }
                            // If no email is available we deliberately leave
                            // ORGANIZER unset — the LOCATION-fallback path
                            // delivers the booking via deliverToRoomCalendar()
                            // and does not need iTIP REPLY mails.
                        }

                        // Add room as ATTENDEE
                        $vEvent->add('ATTENDEE', 'mailto:' . $roomEmail, [
                            'CN' => $matchedRoom['name'],
                            'CUTYPE' => 'ROOM',
                            'ROLE' => 'REQ-PARTICIPANT',
                            'PARTSTAT' => 'NEEDS-ACTION',
                        ]);

                        // Update LOCATION to include room location
                        $vEvent->LOCATION = $this->roomService->buildRoomLocation($matchedRoom);

                        $changed = true;
                        $this->logger->info("RoomVox: Added room {$matchedRoom['id']} as ATTENDEE from LOCATION match");

                        // Save first, then trigger scheduling
                        $node->put($vObject->serialize());

                        // Now trigger scheduling for the room
                        $this->scheduleRoomFromLocation($vObject, $matchedRoom);
                        return; // Already saved
                    }
                }
            }

            // 4. Add LOCATION if room attendees exist but no location
            if (!empty($roomEmails)) {
                $location = (string)($vEvent->LOCATION ?? '');
                if ($location === '') {
                    $roomEmail = $roomEmails[0];
                    $locRoom = $roomMap[$roomEmail] ?? null;
                    if ($locRoom !== null) {
                        $vEvent->LOCATION = $this->roomService->buildRoomLocation($locRoom);
                        $changed = true;
                    }
                }
            }

            if ($changed) {
                $node->put($vObject->serialize());
                $this->logger->info("RoomVox: Fixed CUTYPE/LOCATION in organizer event {$path}");
            }
        } catch (\Throwable $e) {
            $this->logger->debug("RoomVox: fixOrganizerEvent skipped: " . $e->getMessage());
        } finally {
            $this->isFixing = false;
        }
    }

    /**
     * Look up an organizer email + display name for a Nextcloud user id.
     * Returns null if the user does not exist or has no email — callers
     * should then leave ORGANIZER unset rather than fabricate a value.
     *
     * @return array{email: string, cn: ?string}|null
     */
    private function buildOrganizerFromCalendarOwner(string $calendarOwner): ?array {
        $user = $this->userManager->get($calendarOwner);
        if ($user === null) {
            return null;
        }
        $email = $user->getEMailAddress();
        if (empty($email)) {
            return null;
        }
        $displayName = $user->getDisplayName();
        return [
            'email' => $email,
            'cn' => $displayName !== '' ? $displayName : null,
        ];
    }

    /**
     * Find a room by matching LOCATION text against room names/emails
     */
    private function findRoomByLocation(string $location): ?array {
        $location = strtolower(trim($location));

        foreach ($this->getRoomsByEmail() as $room) {
            if (!($room['active'] ?? true)) {
                continue;
            }
            $roomName = strtolower($room['name'] ?? '');
            $roomEmail = strtolower($room['email'] ?? '');
            $emailLocal = explode('@', $roomEmail)[0] ?? '';
            $nameWithLocation = strtolower($this->roomService->buildRoomLocation($room));

            if ($location === $roomName || $location === $roomEmail || $location === $emailLocal || $location === $nameWithLocation) {
                return $room;
            }
        }

        return null;
    }

    /**
     * Manually trigger room scheduling for events that had no ATTENDEE
     * (e.g. eM Client only sets LOCATION).
     */
    private function scheduleRoomFromLocation(\Sabre\VObject\Component\VCalendar $vObject, array $room): void {
        try {
            $vEvent = $vObject->VEVENT ?? null;
            if ($vEvent === null) {
                return;
            }

            $roomId = $room['id'];

            // Permission check (skip — LOCATION-based bookings have no sender context)

            // Conflict check
            $dtStart = $vEvent->DTSTART ? $vEvent->DTSTART->getDateTime() : null;
            $dtEnd = $vEvent->DTEND ? $vEvent->DTEND->getDateTime() : null;
            $uid = (string)($vEvent->UID ?? '');

            if ($this->calDAVService->getRoomCalendarId($room['userId']) === null) {
                $this->logger->error("RoomVox: room {$roomId} has no calendar; ignoring LOCATION booking {$uid}");
                return;
            }

            if ($dtStart !== null && $dtEnd !== null) {
                if ($this->calDAVService->findConflicts($room['userId'], $this->occurrencesOf($vObject, $vEvent, $room), $uid, $room) !== []) {
                    $this->logger->info("RoomVox: Conflict detected for room {$roomId} (LOCATION booking)");
                    return;
                }
            }

            // Auto-accept or tentative
            $partstat = ($room['autoAccept'] ?? false) ? 'ACCEPTED' : 'TENTATIVE';

            // Update PARTSTAT on the room attendee in the vObject
            $roomEmail = strtolower($room['email']);
            $attendees = $vEvent->select('ATTENDEE');
            foreach ($attendees as $attendee) {
                $email = strtolower(RoomService::stripMailto((string)$attendee));
                if ($email === $roomEmail) {
                    $attendee['PARTSTAT'] = $partstat;
                    break;
                }
            }

            // Deliver to room calendar
            $this->calDAVService->deliverToRoomCalendar($room['userId'], $vObject->serialize());

            $this->logger->info("RoomVox: Room {$roomId} booked via LOCATION match (partstat={$partstat})");
        } catch (\Throwable $e) {
            $this->logger->error("RoomVox: Failed to schedule room from LOCATION: " . $e->getMessage());
        }
    }

    /**
     * Check if a booking (including recurring instances) falls within the
     * room's maximum booking horizon. Returns true if no horizon is set
     * or if the booking's furthest date is within the allowed range.
     *
     * @param array $room Room data with optional maxBookingHorizon (in days)
     * @param \Sabre\VObject\Component\VEvent $vEvent The event to check
     */
    private function isWithinHorizon(array $room, \Sabre\VObject\Component\VEvent $vEvent): bool {
        $maxDays = (int)($room['maxBookingHorizon'] ?? 0);
        if ($maxDays <= 0) {
            return true; // No restriction
        }

        $horizon = new \DateTimeImmutable('+' . $maxDays . ' days');

        // For non-recurring events, just check DTEND/DTSTART
        $rrule = $vEvent->RRULE ?? null;
        if ($rrule === null) {
            $dtEnd = $vEvent->DTEND ? $vEvent->DTEND->getDateTime() : null;
            $dtStart = $vEvent->DTSTART ? $vEvent->DTSTART->getDateTime() : null;
            $lastDate = $dtEnd ?? $dtStart;
            if ($lastDate === null) {
                return true;
            }
            return $lastDate <= $horizon;
        }

        // Recurring event: check UNTIL or calculate from COUNT
        $parts = self::rruleParts($vEvent);

        // If UNTIL is set, check it directly
        if (!empty($parts['UNTIL'])) {
            try {
                $until = new \DateTimeImmutable($parts['UNTIL']);
                return $until <= $horizon;
            } catch (\Exception $e) {
                // Couldn't parse UNTIL, be conservative and allow
                return true;
            }
        }

        // If COUNT is set, estimate the last occurrence
        if (!empty($parts['COUNT'])) {
            $count = (int)$parts['COUNT'];
            $freq = strtoupper($parts['FREQ'] ?? 'WEEKLY');
            $interval = (int)($parts['INTERVAL'] ?? 1);
            if ($interval < 1) $interval = 1;

            $dtStart = $vEvent->DTSTART ? $vEvent->DTSTART->getDateTime() : null;
            if ($dtStart === null) {
                return true;
            }

            $startDt = \DateTimeImmutable::createFromInterface($dtStart);

            // Estimate last occurrence based on frequency
            $totalIntervals = ($count - 1) * $interval;
            $lastOccurrence = match ($freq) {
                'DAILY' => $startDt->modify('+' . $totalIntervals . ' days'),
                'WEEKLY' => $startDt->modify('+' . ($totalIntervals * 7) . ' days'),
                'MONTHLY' => $startDt->modify('+' . $totalIntervals . ' months'),
                'YEARLY' => $startDt->modify('+' . $totalIntervals . ' years'),
                default => $startDt->modify('+' . ($totalIntervals * 7) . ' days'),
            };

            return $lastOccurrence <= $horizon;
        }

        // RRULE with neither UNTIL nor COUNT = infinite recurrence → always exceeds horizon
        $this->logger->info("RoomVox: Recurring event without UNTIL or COUNT — exceeds horizon");
        return false;
    }

    /**
     * The occurrences of an incoming event that still lie ahead, as
     * [start, end] pairs.
     *
     * A single event is one occurrence. A recurring one is expanded with
     * Sabre's EventIterator over the whole calendar object, the same way
     * CalDAVService::hasConflict() expands existing series, so EXDATE and
     * RECURRENCE-ID overrides count (issue #46). Occurrences that have ended
     * are skipped: editing a series that began long ago must neither use up
     * the limits below on past dates nor be refused for them. A series with
     * an end is checked up to that end; one without is checked up to the
     * room's booking horizon, or a year ahead when there is none.
     *
     * @return list<array{0: \DateTimeInterface, 1: \DateTimeInterface}>
     */
    private function occurrencesOf(\Sabre\VObject\Document $vCalendar, \Sabre\VObject\Component\VEvent $vEvent, array $room): array {
        $start = $vEvent->DTSTART ? $vEvent->DTSTART->getDateTime() : null;
        $end = $vEvent->DTEND ? $vEvent->DTEND->getDateTime() : null;
        if ($start === null || $end === null) {
            return [];
        }
        if (!isset($vEvent->RRULE)) {
            return [[$start, $end]];
        }

        $now = new \DateTimeImmutable();
        $parts = self::rruleParts($vEvent);
        $horizonDays = (int)($room['maxBookingHorizon'] ?? 0);
        $limit = null;
        if ($horizonDays > 0) {
            $limit = $now->modify('+' . $horizonDays . ' days');
        } elseif (empty($parts['UNTIL']) && empty($parts['COUNT'])) {
            $limit = $now->modify('+1 year');
        }

        $occurrences = [];
        try {
            $iter = new \Sabre\VObject\Recur\EventIterator($vCalendar, (string)($vEvent->UID ?? ''));
            // Straight to the first occurrence that has not ended, so past
            // dates cannot use up the cap below.
            $iter->fastForward($now);
            while ($iter->valid()) {
                $occStart = $iter->getDtStart();
                if ($limit !== null && $occStart > $limit) {
                    break;
                }
                $occurrences[] = [$occStart, $iter->getDtEnd() ?? $occStart];
                if (count($occurrences) >= self::MAX_CHECKED_OCCURRENCES) {
                    $this->logger->warning('RoomVox: recurring booking ' . ($vEvent->UID ?? '') . ' checked for its next ' . self::MAX_CHECKED_OCCURRENCES . ' occurrences only');
                    break;
                }
                $iter->next();
            }
        } catch (\Throwable $e) {
            $this->logger->warning('RoomVox: could not expand recurring booking ' . ($vEvent->UID ?? '') . ': ' . $e->getMessage());
            return [[$start, $end]];
        }

        // Empty when the whole series lies in the past: nothing ahead to check.
        return $occurrences;
    }

    /**
     * The parts of an event's RRULE, upper-cased keys.
     *
     * @return array<string, string>
     */
    private static function rruleParts(\Sabre\VObject\Component\VEvent $vEvent): array {
        $parts = [];
        foreach (explode(';', (string)($vEvent->RRULE ?? '')) as $part) {
            $kv = explode('=', $part, 2);
            if (count($kv) === 2) {
                $parts[strtoupper($kv[0])] = $kv[1];
            }
        }
        return $parts;
    }

    /**
     * The dates to name in a decline mail: none for a single event, whose
     * date the mail shows already, otherwise the offending occurrences. A
     * series counts as one even with a single date left ahead; the mail's
     * own date is then the series' first, which may lie in the past.
     *
     * @param list<array{0: \DateTimeInterface, 1: \DateTimeInterface}> $offending
     * @return list<\DateTimeInterface>
     */
    private function listedDates(array $offending, \Sabre\VObject\Component\VEvent $vEvent): array {
        return isset($vEvent->RRULE) ? array_map(fn (array $o) => $o[0], $offending) : [];
    }

    /**
     * Check if a booking falls within the room's availability rules.
     * Returns true if no rules are configured or if the booking fits within at least one rule.
     */
    private function isWithinAvailability(array $room, \DateTimeInterface $start, \DateTimeInterface $end): bool {
        $rules = $room['availabilityRules'] ?? [];
        if (empty($rules['enabled']) || empty($rules['rules'])) {
            return true; // No restrictions
        }

        foreach ($rules['rules'] as $rule) {
            if ($this->bookingFitsRule($start, $end, $rule)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check if a booking fits entirely within a single availability rule.
     * The booking's start and end must fall on allowed days and within the time window.
     */
    private function bookingFitsRule(\DateTimeInterface $start, \DateTimeInterface $end, array $rule): bool {
        $allowedDays = $rule['days'] ?? [];
        $ruleStart = $rule['startTime'] ?? '00:00';
        $ruleEnd = $rule['endTime'] ?? '23:59';

        if (empty($allowedDays)) {
            return false;
        }

        // Get day of week (0=Sunday, 6=Saturday) matching our data model
        $startDay = (int)$start->format('w');
        $endDay = (int)$end->format('w');
        $startTime = $start->format('H:i');
        $endTime = $end->format('H:i');

        // Check if start and end are on the same day
        $startDate = $start->format('Y-m-d');
        $endDate = $end->format('Y-m-d');

        if ($startDate === $endDate) {
            // Same day: check day is allowed and times fit
            return in_array($startDay, $allowedDays, true)
                && $startTime >= $ruleStart
                && $endTime <= $ruleEnd;
        }

        // Multi-day booking: check all days in range
        $current = \DateTimeImmutable::createFromInterface($start);
        $endDt = \DateTimeImmutable::createFromInterface($end);

        while ($current->format('Y-m-d') <= $endDt->format('Y-m-d')) {
            $day = (int)$current->format('w');
            if (!in_array($day, $allowedDays, true)) {
                return false;
            }

            // First day: start time must be >= rule start
            if ($current->format('Y-m-d') === $startDate) {
                if ($current->format('H:i') < $ruleStart) {
                    return false;
                }
            }

            // Last day: end time must be <= rule end
            if ($current->format('Y-m-d') === $endDate) {
                if ($endDt->format('H:i') > $ruleEnd) {
                    return false;
                }
            }

            $current = $current->modify('+1 day')->setTime(0, 0);
        }

        return true;
    }

    /**
     * Enrich the room attendee in the iTIP message:
     * - Fix CUTYPE from INDIVIDUAL to ROOM (iOS sends INDIVIDUAL)
     * - Add LOCATION if missing
     */
    private function enrichRoomAttendee(ITip\Message $message, array $room): void {
        if ($message->message === null) {
            return;
        }

        try {
            $vEvent = $message->message->VEVENT ?? null;
            if ($vEvent === null) {
                return;
            }

            $recipientEmail = strtolower(RoomService::stripMailto($message->recipient));

            // Fix CUTYPE on room attendee
            $attendees = $vEvent->select('ATTENDEE');
            foreach ($attendees as $attendee) {
                $email = strtolower(RoomService::stripMailto((string)$attendee));
                if ($email === $recipientEmail) {
                    $cutype = isset($attendee['CUTYPE']) ? (string)$attendee['CUTYPE'] : '';
                    if ($cutype !== 'ROOM') {
                        $attendee['CUTYPE'] = 'ROOM';
                    }
                    break;
                }
            }

            // Add LOCATION if not present
            $location = (string)($vEvent->LOCATION ?? '');
            if ($location === '') {
                $vEvent->LOCATION = $this->roomService->buildRoomLocation($room);
            }
        } catch (\Throwable $e) {
            $this->logger->warning("RoomVox: Failed to enrich room attendee: " . $e->getMessage());
        }
    }

    /**
     * Set PARTSTAT for the room attendee in the iTIP message
     */
    private function setPartstat(ITip\Message $message, string $partstat): void {
        if ($message->message === null) {
            return;
        }

        try {
            $vEvent = $message->message->VEVENT ?? null;
            if ($vEvent === null) {
                return;
            }

            $attendees = $vEvent->select('ATTENDEE');
            foreach ($attendees as $attendee) {
                $email = RoomService::stripMailto((string)$attendee);
                $recipientEmail = RoomService::stripMailto($message->recipient);

                if (strtolower($email) === strtolower($recipientEmail)) {
                    $attendee['PARTSTAT'] = $partstat;
                    break;
                }
            }
        } catch (\Throwable $e) {
            $this->logger->warning("RoomVox: Failed to set PARTSTAT: " . $e->getMessage());
        }
    }

    /**
     * Extract VEVENT from iTIP message
     */
    private function extractVEvent(ITip\Message $message): ?\Sabre\VObject\Component\VEvent {
        if ($message->message === null) {
            return null;
        }

        return $message->message->VEVENT ?? null;
    }

    /**
     * Extract user ID from principal URI or mailto
     */
    private function extractUserId(string $sender): ?string {
        // Handle principals/users/xxx format
        $prefix = 'principals/users/';
        if (str_starts_with($sender, $prefix)) {
            return substr($sender, strlen($prefix));
        }

        // Handle mailto: format — find Nextcloud user by email
        if (str_starts_with(strtolower($sender), 'mailto:')) {
            $email = substr($sender, 7);
            $users = $this->userManager->getByEmail($email);
            if (count($users) === 1) {
                return $users[0]->getUID();
            }
            // Multiple matches or none: return null (handled by caller).
            // Promoted to warning + uid sample so permission denies caused by
            // duplicate email accounts (e.g. LDAP/AD imports) are visible in
            // the standard log without enabling debug-level (issue #15B).
            $matchCount = count($users);
            if ($matchCount === 0) {
                $this->logger->warning("RoomVox: No NC user matches sender mailto:{$email} — booking will be denied if permissions are configured");
            } else {
                $sampleUids = array_map(fn($u) => $u->getUID(), array_slice($users, 0, 3));
                $sample = implode(', ', $sampleUids);
                $more = $matchCount > 3 ? " + " . ($matchCount - 3) . " more" : '';
                $this->logger->warning("RoomVox: Sender mailto:{$email} resolves to {$matchCount} NC users ({$sample}{$more}) — ambiguous, booking will be denied if permissions are configured");
            }
            return null;
        }

        return null;
    }

}
