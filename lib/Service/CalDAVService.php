<?php

declare(strict_types=1);

namespace OCA\RoomVox\Service;

use OCA\DAV\CalDAV\CalDavBackend;
use OCA\RoomVox\Service\Exchange\ExchangeSyncService;
use OCP\Calendar\Room\IManager as IRoomManager;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;
use Sabre\VObject\Reader;

class CalDAVService {
    /** The uri of the calendar Nextcloud creates for a room resource */
    public const ROOM_CALENDAR_URI = 'calendar';

    private ?ExchangeSyncService $exchangeSyncService = null;
    private ?RoomService $roomService = null;
    private ?IRoomManager $roomManager = null;

    /** @var array<string, string> Cached roomUserId → lowercase room email */
    private array $roomEmailByUserId = [];

    public function __construct(
        private CalDavBackend $calDavBackend,
        private IUserManager $userManager,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Set the Exchange sync service for enhanced conflict checking.
     * Called via late injection from Application::boot().
     */
    public function setExchangeSyncService(ExchangeSyncService $service): void {
        $this->exchangeSyncService = $service;
    }

    /**
     * Set Nextcloud's room manager, which creates room calendars.
     * Called via late injection from Application::boot().
     */
    public function setRoomManager(IRoomManager $roomManager): void {
        $this->roomManager = $roomManager;
    }

    /**
     * Set the room service, used to resolve which ATTENDEE line belongs to the
     * room whose calendar is being read. Late injection keeps CalDAVService
     * constructible without it (RoomService itself never needs CalDAVService,
     * so this is for test ergonomics rather than a dependency cycle).
     */
    public function setRoomService(RoomService $service): void {
        $this->roomService = $service;
    }

    /**
     * Resolve the email address of the room owning $roomUserId, or '' when it
     * cannot be determined (no RoomService injected, or unknown user id).
     */
    private function getRoomEmail(string $roomUserId): string {
        if (isset($this->roomEmailByUserId[$roomUserId])) {
            return $this->roomEmailByUserId[$roomUserId];
        }

        $email = '';
        if ($this->roomService !== null) {
            $room = $this->roomService->getRoomByUserId($roomUserId);
            if ($room !== null) {
                $email = strtolower(RoomService::stripMailto((string)($room['email'] ?? '')));
            }
        }

        return $this->roomEmailByUserId[$roomUserId] = $email;
    }

    /**
     * Find the PARTSTAT of a specific room's ATTENDEE line in an event.
     *
     * An event booked into two rooms carries BOTH room attendees, and each room
     * calendar holds a copy of that same event. Matching on "first CUTYPE=ROOM"
     * therefore reports the *other* room's status once a second room is added
     * (issue #22), so the owning room's email is matched first and the CUTYPE
     * heuristic only serves as a fallback for single-room events.
     *
     * @return string PARTSTAT value, defaulting to 'NEEDS-ACTION'
     */
    private function extractRoomPartstat(
        \Sabre\VObject\Component\VEvent $vEvent,
        string $roomEmail,
        string $organizerEmail,
    ): string {
        $attendees = $vEvent->select('ATTENDEE');

        // 1. Exact match on the owning room's own attendee line.
        if ($roomEmail !== '') {
            foreach ($attendees as $attendee) {
                $email = strtolower(RoomService::stripMailto((string)$attendee));
                if ($email === $roomEmail) {
                    return isset($attendee['PARTSTAT']) ? (string)$attendee['PARTSTAT'] : 'NEEDS-ACTION';
                }
            }
        }

        // 2. Fallback: first CUTYPE=ROOM, then first non-organizer attendee
        //    (clients like iOS send CUTYPE=INDIVIDUAL for rooms).
        $fallbackPartstat = null;
        foreach ($attendees as $attendee) {
            $cutype = isset($attendee['CUTYPE']) ? (string)$attendee['CUTYPE'] : '';
            if ($cutype === 'ROOM') {
                return isset($attendee['PARTSTAT']) ? (string)$attendee['PARTSTAT'] : 'NEEDS-ACTION';
            }
            $attendeeEmail = strtolower(RoomService::stripMailto((string)$attendee));
            if ($attendeeEmail !== $organizerEmail && $fallbackPartstat === null) {
                $fallbackPartstat = isset($attendee['PARTSTAT']) ? (string)$attendee['PARTSTAT'] : 'NEEDS-ACTION';
            }
        }

        return $fallbackPartstat ?? 'NEEDS-ACTION';
    }

    /**
     * Give a newly created room its calendar, and return the calendar's uri.
     *
     * A room's bookings live in the calendar Nextcloud keeps for the room
     * resource, principals/calendar-rooms/roomvox-<id>. Nextcloud creates it
     * when it syncs the room backends, and that sync stops with an error when
     * a calendar with that uri already exists, so RoomVox asks for the sync
     * instead of creating the calendar itself. RoomVox used to provision a
     * calendar of its own under principals/users/rb_<id> as well; bookings
     * landed there until Nextcloud's appeared and were invisible from then on.
     *
     * The room is new, so a calendar that is already there belongs to an
     * earlier room with the same id whose removal never reached Nextcloud.
     * It is emptied rather than deleted: Nextcloud still knows the id, so it
     * would not create the calendar again.
     *
     * @throws \RuntimeException When there is no calendar afterwards
     */
    public function provisionCalendar(string $roomUserId): string {
        $calendarId = $this->getRoomCalendarId($roomUserId);

        if ($calendarId !== null) {
            $leftover = $this->calDavBackend->getCalendarObjects($calendarId);
            if ($leftover !== []) {
                $this->logger->warning('RoomVox: new room ' . $roomUserId . ' inherited a calendar with ' . count($leftover) . ' objects; removing them');
                foreach ($leftover as $object) {
                    $this->calDavBackend->deleteCalendarObject($calendarId, $object['uri'], CalDavBackend::CALENDAR_TYPE_CALENDAR, true);
                }
            }
        } else {
            if ($this->roomManager === null) {
                throw new \RuntimeException('Cannot provision a calendar for room ' . $roomUserId . ': the room manager is not available');
            }
            $this->roomManager->update();
            $calendarId = $this->getRoomCalendarId($roomUserId);
        }

        if ($calendarId === null) {
            throw new \RuntimeException('Nextcloud did not create a calendar for room ' . $roomUserId);
        }

        $this->logger->info("Calendar ready for room: {$roomUserId}");
        return self::ROOM_CALENDAR_URI;
    }

    /**
     * Move bookings out of the calendar RoomVox used to provision itself.
     *
     * Rooms created before RoomVox relied on Nextcloud's room calendar alone
     * can have bookings in principals/users/rb_<id>, made before Nextcloud's
     * calendar existed; RoomVox has not read that calendar since. They are
     * copied into the room calendar, unless an event with the same UID is
     * already there, and each original is deleted only once its copy exists.
     * A booking that cannot be moved stays where it is and keeps the old
     * calendar from being deleted, so nothing is lost and a later run can
     * retry. Safe to run more than once.
     *
     * UIDs are compared as Nextcloud parsed and stored them, not read from
     * the iCalendar text, where long ones are folded over several lines.
     *
     * @return array{moved: int, skipped: int, failed: int} skipped = UID already present
     */
    public function moveLegacyBookings(string $roomUserId): array {
        $result = ['moved' => 0, 'skipped' => 0, 'failed' => 0];

        $legacyId = $this->getCalendarId($roomUserId);
        $roomCalendarId = $this->getRoomCalendarId($roomUserId);
        if ($legacyId === null || $roomCalendarId === null || $legacyId === $roomCalendarId) {
            return $result;
        }

        $presentUids = [];
        foreach ($this->calDavBackend->getCalendarObjects($roomCalendarId) as $object) {
            $uid = $this->calDavBackend->getCalendarObject($roomCalendarId, $object['uri'])['uid'] ?? null;
            if ($uid !== null && $uid !== '') {
                $presentUids[$uid] = true;
            }
        }

        foreach ($this->calDavBackend->getCalendarObjects($legacyId) as $object) {
            try {
                $full = $this->calDavBackend->getCalendarObject($legacyId, $object['uri']);
                if ($full === null) {
                    continue;
                }
                $uid = $full['uid'] ?? null;

                if ($uid !== null && $uid !== '' && isset($presentUids[$uid])) {
                    $this->logger->warning("RoomVox: booking {$uid} of {$roomUserId} exists in both calendars; keeping the room calendar's copy");
                    $result['skipped']++;
                } else {
                    $this->calDavBackend->createCalendarObject($roomCalendarId, $object['uri'], $full['calendardata'] ?? '');
                    $result['moved']++;
                }
                $this->calDavBackend->deleteCalendarObject($legacyId, $object['uri'], CalDavBackend::CALENDAR_TYPE_CALENDAR, true);
            } catch (\Throwable $e) {
                $this->logger->error("RoomVox: could not move booking {$object['uri']} of {$roomUserId}; it stays in the old calendar: " . $e->getMessage());
                $result['failed']++;
            }
        }

        if ($result['failed'] === 0) {
            $this->calDavBackend->deleteCalendar($legacyId, true);
        }
        if ($result['moved'] > 0 || $result['skipped'] > 0 || $result['failed'] > 0) {
            $this->logger->info("RoomVox: {$roomUserId}: moved {$result['moved']} bookings into the room calendar, {$result['skipped']} already there, {$result['failed']} failed");
        }

        return $result;
    }

    /**
     * Remove a deleted room's bookings and calendars.
     *
     * The calendar RoomVox used to provision under the room's user principal
     * is deleted permanently: a soft delete would keep its slot and block a
     * room recreated with the same id (issue #44). Nextcloud's room calendar
     * is only emptied. Nextcloud deletes it itself once the room has left the
     * backend, and if RoomVox deleted it first and the same id came back
     * before Nextcloud synced, Nextcloud would not create it again.
     */
    public function deleteCalendar(string $roomUserId): void {
        $legacyId = $this->getCalendarId($roomUserId);
        $roomCalendarId = $this->getRoomCalendarId($roomUserId);
        if ($legacyId === null && $roomCalendarId === null) {
            $this->logger->warning("No calendar found for room: {$roomUserId}");
            return;
        }

        try {
            if ($roomCalendarId !== null) {
                foreach ($this->calDavBackend->getCalendarObjects($roomCalendarId) as $object) {
                    $this->calDavBackend->deleteCalendarObject($roomCalendarId, $object['uri'], CalDavBackend::CALENDAR_TYPE_CALENDAR, true);
                }
            }
            if ($legacyId !== null) {
                $this->calDavBackend->deleteCalendar($legacyId, true);
            }
            $this->logger->info("Calendar deleted for room: {$roomUserId}");
        } catch (\Exception $e) {
            $this->logger->error("Failed to delete calendar for {$roomUserId}: " . $e->getMessage());
            throw $e;
        }
    }

    /**
     * Get all bookings (events) from a room's calendar
     */
    public function getBookings(string $roomUserId, ?string $from = null, ?string $to = null): array {
        $calendarId = $this->getRoomCalendarId($roomUserId);
        if ($calendarId === null) {
            // Nothing can be stored in a room without a calendar, so for a
            // list "no bookings" is true. Callers that would turn an empty list
            // into "free" check getRoomCalendarId() themselves (issue #44).
            $this->logger->warning("RoomVox: room {$roomUserId} has no calendar; reporting no bookings");
            return [];
        }

        $objects = $this->calDavBackend->getCalendarObjects($calendarId);
        $bookings = [];
        $roomEmail = $this->getRoomEmail($roomUserId);

        foreach ($objects as $object) {
            $fullObject = $this->calDavBackend->getCalendarObject($calendarId, $object['uri']);
            if ($fullObject === null) {
                continue;
            }

            $calendarData = $fullObject['calendardata'] ?? '';
            if (empty($calendarData)) {
                continue;
            }

            try {
                $vObject = Reader::read($calendarData);
                $masterEvent = $vObject->VEVENT ?? null;
                if ($masterEvent === null) {
                    continue;
                }

                // Expand recurring events into individual occurrences.
                // We previously used VCalendar::expand(), but it silently returns
                // only the master event when the VTIMEZONE contains DST DAYLIGHT/
                // STANDARD components with 1970 DTSTARTs (the standard NC Calendar
                // output). Sabre's EventIterator handles that case correctly.
                $hasRrule = isset($masterEvent->RRULE);
                if ($hasRrule) {
                    $expandStart = $from ? new \DateTimeImmutable($from) : new \DateTimeImmutable('now');
                    $expandEnd = $to ? new \DateTimeImmutable($to) : $expandStart->modify('+1 year');
                    $vEvents = [];
                    try {
                        $iter = new \Sabre\VObject\Recur\EventIterator($vObject, (string)$masterEvent->UID);
                        // EventIterator iterates from the master DTSTART; advance
                        // to the requested window start, then collect until end.
                        $safety = 0;
                        while ($iter->valid() && $safety < 10000) {
                            $occStart = $iter->getDtStart();
                            if ($occStart >= $expandEnd) {
                                break;
                            }
                            $occEnd = $iter->getDtEnd();
                            if ($occEnd === null || $occEnd > $expandStart) {
                                $vEvents[] = $iter->getEventObject();
                            }
                            $iter->next();
                            $safety++;
                        }
                    } catch (\Exception $e) {
                        $this->logger->warning("EventIterator failed for {$object['uri']}: " . $e->getMessage());
                        $vEvents = [$masterEvent];
                    }
                    if (empty($vEvents)) {
                        continue;
                    }
                } else {
                    $vEvents = [$masterEvent];
                }

                // Extract organizer from master event (same for all occurrences)
                $organizer = '';
                $organizerName = '';
                if ($masterEvent->ORGANIZER) {
                    $organizer = RoomService::stripMailto((string)$masterEvent->ORGANIZER);
                    $organizerName = isset($masterEvent->ORGANIZER['CN']) ? (string)$masterEvent->ORGANIZER['CN'] : $organizer;
                }

                // Extract PARTSTAT from master event (same for all occurrences).
                // Matched on this room's own attendee line so a second room on
                // the same event does not report the first room's status (#22).
                $organizerEmail = $organizer ? strtolower(RoomService::stripMailto($organizer)) : '';
                $partstat = $this->extractRoomPartstat($masterEvent, $roomEmail, $organizerEmail);

                $uid = (string)($masterEvent->UID ?? $object['uri']);
                $summary = (string)($masterEvent->SUMMARY ?? '');
                $description = (string)($masterEvent->DESCRIPTION ?? '');
                $status = (string)($masterEvent->STATUS ?? '');
                $location = (string)($masterEvent->LOCATION ?? '');

                $isAllDay = $this->isAllDayEvent($masterEvent);
                $isWallClock = self::isWallClock($masterEvent->DTSTART);

                foreach ($vEvents as $evt) {
                    $dtStart = $evt->DTSTART ? $evt->DTSTART->getDateTime() : null;
                    $dtEnd = $evt->DTEND ? $evt->DTEND->getDateTime() : null;

                    // Filter non-recurring events by date range
                    if (!$hasRrule) {
                        if ($from !== null && $dtEnd !== null) {
                            if ($dtEnd < new \DateTime($from)) {
                                continue;
                            }
                        }
                        if ($to !== null && $dtStart !== null) {
                            if ($dtStart > new \DateTime($to)) {
                                continue;
                            }
                        }
                    }

                    $recurrenceId = $evt->{'RECURRENCE-ID'} ? $evt->{'RECURRENCE-ID'}->getDateTime()->format('c') : null;

                    $bookings[] = [
                        'uid' => $uid,
                        'uri' => $object['uri'],
                        'summary' => $summary,
                        'description' => $description,
                        'dtstart' => $this->formatEventDate($dtStart, $isAllDay),
                        'dtend' => $this->formatEventDate($dtEnd, $isAllDay),
                        'allDay' => $isAllDay,
                        'wallClock' => $isWallClock,
                        'organizer' => $organizer,
                        'organizerName' => $organizerName,
                        'partstat' => $partstat,
                        'status' => $status,
                        'location' => $location,
                        'recurrenceId' => $recurrenceId,
                    ];
                }
            } catch (\Exception $e) {
                $this->logger->warning("Failed to parse calendar object {$object['uri']}: " . $e->getMessage());
                continue;
            }
        }

        // Sort by start time. Comparing the serialised strings is not
        // chronological once offsets differ: API bookings are stored in UTC
        // and come back as +00:00, CalDAV ones keep their own zone (+02:00).
        usort($bookings, function ($a, $b) {
            return (int)strtotime($a['dtstart'] ?? '') <=> (int)strtotime($b['dtstart'] ?? '');
        });

        return $bookings;
    }

    /**
     * Is this an all-day event, i.e. is DTSTART a DATE rather than a DATE-TIME?
     *
     * An all-day VEVENT carries `DTSTART;VALUE=DATE:20260813` — a calendar date
     * with no time and no zone. Sabre still hands that back as a DateTime at
     * midnight, so serialising it with format('c') invents an instant: rendered
     * east of UTC that midnight becomes 02:00 and the event appears to run into
     * the next day (issue #27). Detecting it lets us emit a bare date instead.
     */
    private function isAllDayEvent(?\Sabre\VObject\Component\VEvent $vEvent): bool {
        if ($vEvent === null || !$vEvent->DTSTART) {
            return false;
        }

        return self::isDateOnly($vEvent->DTSTART);
    }

    /**
     * Is this DTSTART a DATE rather than a DATE-TIME, i.e. an all-day event?
     */
    public static function isDateOnly(?\Sabre\VObject\Property $dtStart): bool {
        if ($dtStart === null) {
            return false;
        }

        // Preferred: ask the property itself (Sabre\VObject\Property\ICalendar\DateTime).
        if (method_exists($dtStart, 'hasTime')) {
            return !$dtStart->hasTime();
        }

        // Fallback: the explicit VALUE=DATE parameter.
        $valueType = isset($dtStart['VALUE']) ? strtoupper((string)$dtStart['VALUE']) : '';
        return $valueType === 'DATE';
    }

    /**
     * Does this DTSTART hold a wall-clock value rather than an instant?
     *
     * True for all-day dates and for floating times (no TZID, no `Z`). Sabre
     * hands both back as a DateTime in PHP's zone, which under Nextcloud is
     * UTC, so converting them to another zone would invent a shift: an
     * all-day booking would start at 02:00 or on the previous day (#27).
     * Anything that renders these for people has to print them as stored.
     */
    public static function isWallClock(?\Sabre\VObject\Property $dtStart): bool {
        if ($dtStart === null) {
            return false;
        }

        return self::isDateOnly($dtStart)
            || (method_exists($dtStart, 'isFloating') && $dtStart->isFloating());
    }

    /**
     * Serialise an event boundary: bare `Y-m-d` for all-day events, full
     * ISO-8601 with offset otherwise.
     */
    private function formatEventDate(?\DateTimeInterface $date, bool $isAllDay): ?string {
        if ($date === null) {
            return null;
        }
        return $isAllDay ? $date->format('Y-m-d') : $date->format('c');
    }

    /**
     * Get raw VObject calendar objects for a room without expanding RRULE.
     *
     * Used by the iCal feed: clients (Apple Calendar, Thunderbird, Outlook)
     * expand RRULE themselves. Server-side expansion + emitting N VEVENTs with
     * the same UID violates RFC 5545 §3.8.4.7 and causes clients to dedupe
     * to a single occurrence (issue #4).
     *
     * @param string|null $acceptedOnly If 'ACCEPTED', filter out series whose
     *        room attendee PARTSTAT is not ACCEPTED.
     * @return array<int, array{uri: string, vobject: \Sabre\VObject\Document, partstat: string}>
     */
    public function getRawCalendarObjects(string $roomUserId, ?string $acceptedOnly = null): array {
        $calendarId = $this->getRoomCalendarId($roomUserId);
        if ($calendarId === null) {
            return [];
        }

        $objects = $this->calDavBackend->getCalendarObjects($calendarId);
        $result = [];
        $roomEmail = $this->getRoomEmail($roomUserId);

        foreach ($objects as $object) {
            $fullObject = $this->calDavBackend->getCalendarObject($calendarId, $object['uri']);
            if ($fullObject === null) {
                continue;
            }

            $calendarData = $fullObject['calendardata'] ?? '';
            if (empty($calendarData)) {
                continue;
            }

            try {
                $vObject = Reader::read($calendarData);
                $masterEvent = $vObject->VEVENT ?? null;
                if ($masterEvent === null) {
                    continue;
                }

                // PARTSTAT extraction shared with getBookings(): this room's own
                // attendee line first, CUTYPE=ROOM / non-organizer only as a
                // fallback for single-room events (#22).
                $organizerEmail = '';
                if ($masterEvent->ORGANIZER) {
                    $organizerEmail = strtolower(RoomService::stripMailto((string)$masterEvent->ORGANIZER));
                }

                $partstat = $this->extractRoomPartstat($masterEvent, $roomEmail, $organizerEmail);

                if ($acceptedOnly !== null && $partstat !== $acceptedOnly) {
                    continue;
                }

                $result[] = [
                    'uri' => $object['uri'],
                    'vobject' => $vObject,
                    'calendardata' => $calendarData,
                    'partstat' => $partstat,
                ];
            } catch (\Exception $e) {
                $this->logger->warning("Failed to parse calendar object {$object['uri']}: " . $e->getMessage());
                continue;
            }
        }

        return $result;
    }

    /**
     * Update the PARTSTAT of a room attendee in a booking.
     *
     * Returns booking metadata on success (for notifications/organizer sync), null on failure.
     */
    public function updateBookingPartstat(string $roomUserId, string $bookingUid, string $partstat): ?array {
        $calendarId = $this->getRoomCalendarId($roomUserId);
        if ($calendarId === null) {
            return null;
        }

        $objects = $this->calDavBackend->getCalendarObjects($calendarId);

        foreach ($objects as $object) {
            $fullObject = $this->calDavBackend->getCalendarObject($calendarId, $object['uri']);
            if ($fullObject === null) {
                continue;
            }

            $calendarData = $fullObject['calendardata'] ?? '';
            if (empty($calendarData)) {
                continue;
            }

            try {
                $vObject = Reader::read($calendarData);
                $vEvent = $vObject->VEVENT ?? null;
                if ($vEvent === null) {
                    continue;
                }

                $uid = (string)($vEvent->UID ?? '');
                if ($uid !== $bookingUid) {
                    continue;
                }

                // Extract booking metadata before updating
                $orgEmail = '';
                $orgName = '';
                if ($vEvent->ORGANIZER) {
                    $orgEmail = strtolower(RoomService::stripMailto((string)$vEvent->ORGANIZER));
                    $orgName = isset($vEvent->ORGANIZER['CN']) ? (string)$vEvent->ORGANIZER['CN'] : '';
                }
                $roomEmail = '';

                // Update PARTSTAT for this room's attendee line. On an event
                // booked into two rooms both room attendees are present, so
                // matching the owning room's email first prevents approving
                // room B from writing onto room A's line (#22).
                $attendees = $vEvent->select('ATTENDEE');
                $updated = false;
                $ownEmail = $this->getRoomEmail($roomUserId);
                if ($ownEmail !== '') {
                    foreach ($attendees as $attendee) {
                        $email = strtolower(RoomService::stripMailto((string)$attendee));
                        if ($email === $ownEmail) {
                            $attendee['PARTSTAT'] = $partstat;
                            $roomEmail = $email;
                            $updated = true;
                            break;
                        }
                    }
                }
                if (!$updated) {
                    foreach ($attendees as $attendee) {
                        $cutype = isset($attendee['CUTYPE']) ? (string)$attendee['CUTYPE'] : '';
                        if ($cutype === 'ROOM') {
                            $attendee['PARTSTAT'] = $partstat;
                            $roomEmail = strtolower(RoomService::stripMailto((string)$attendee));
                            $updated = true;
                            break;
                        }
                    }
                }
                if (!$updated) {
                    // Fallback: update first non-organizer attendee
                    foreach ($attendees as $attendee) {
                        $attendeeEmail = strtolower(RoomService::stripMailto((string)$attendee));
                        if ($attendeeEmail !== $orgEmail) {
                            $attendee['PARTSTAT'] = $partstat;
                            $roomEmail = $attendeeEmail;
                            break;
                        }
                    }
                }

                // Update STATUS based on partstat
                if ($partstat === 'ACCEPTED') {
                    $vEvent->STATUS = 'CONFIRMED';
                } elseif ($partstat === 'DECLINED') {
                    $vEvent->STATUS = 'CANCELLED';
                }

                $this->calDavBackend->updateCalendarObject(
                    $calendarId,
                    $object['uri'],
                    $vObject->serialize()
                );

                $this->logger->info("Updated booking {$bookingUid} PARTSTAT to {$partstat}");

                $dtStart = $vEvent->DTSTART ? $vEvent->DTSTART->getDateTime() : null;
                $dtEnd = $vEvent->DTEND ? $vEvent->DTEND->getDateTime() : null;

                return [
                    'uid' => $uid,
                    'summary' => (string)($vEvent->SUMMARY ?? ''),
                    'organizerEmail' => $orgEmail,
                    'organizerName' => $orgName,
                    'dtstart' => $dtStart ? $dtStart->format('c') : null,
                    'dtend' => $dtEnd ? $dtEnd->format('c') : null,
                    'wallClock' => self::isWallClock($vEvent->DTSTART),
                    'allDay' => self::isDateOnly($vEvent->DTSTART),
                    'roomEmail' => $roomEmail,
                ];
            } catch (\Exception $e) {
                $this->logger->error("Failed to update booking {$bookingUid}: " . $e->getMessage());
                return null;
            }
        }

        $this->logger->warning("Booking not found: {$bookingUid}");
        return null;
    }

    /**
     * Update the room attendee's PARTSTAT in the organizer's calendar event.
     *
     * When a manager accepts/declines via the admin UI, the room's own calendar
     * is updated by updateBookingPartstat(). This method propagates the change
     * to the organizer's copy so their calendar reflects the response.
     */
    public function updateOrganizerEventPartstat(string $organizerEmail, string $bookingUid, string $partstat, string $roomEmail, ?string $recurrenceId = null): bool {
        $users = $this->userManager->getByEmail($organizerEmail);
        if (count($users) !== 1) {
            $this->logger->debug("RoomVox: Could not resolve organizer {$organizerEmail} to a unique NC user (found " . count($users) . ")");
            return false;
        }

        $organizerUserId = $users[0]->getUID();
        $principalUri = 'principals/users/' . $organizerUserId;
        $calendars = $this->calDavBackend->getCalendarsForUser($principalUri);

        foreach ($calendars as $calendar) {
            $calendarId = (int)$calendar['id'];
            $objects = $this->calDavBackend->getCalendarObjects($calendarId);

            foreach ($objects as $object) {
                $fullObject = $this->calDavBackend->getCalendarObject($calendarId, $object['uri']);
                if ($fullObject === null) {
                    continue;
                }

                $calendarData = $fullObject['calendardata'] ?? '';
                if (empty($calendarData)) {
                    continue;
                }

                try {
                    $vObject = Reader::read($calendarData);
                    $master = $this->findMasterVEvent($vObject);
                    if ($master === null) {
                        continue;
                    }

                    $uid = (string)($master->UID ?? '');
                    if ($uid !== $bookingUid) {
                        continue;
                    }

                    $target = $master;

                    if ($recurrenceId !== null) {
                        $target = $this->resolveOrCreateOverride($vObject, $master, $recurrenceId);
                        if ($target === null) {
                            $this->logger->debug("RoomVox: Could not resolve override for {$bookingUid} @ {$recurrenceId}");
                            return false;
                        }
                    }

                    $attendees = $target->select('ATTENDEE');
                    $changed = false;
                    foreach ($attendees as $attendee) {
                        $email = strtolower(RoomService::stripMailto((string)$attendee));
                        if ($email === $roomEmail) {
                            if ($partstat === 'DECLINED') {
                                $target->remove($attendee);
                                unset($target->LOCATION);
                            } else {
                                $attendee['PARTSTAT'] = $partstat;
                            }
                            $changed = true;
                            break;
                        }
                    }

                    if (!$changed) {
                        $this->logger->debug("RoomVox: Room attendee {$roomEmail} not found in organizer event {$bookingUid}");
                        return false;
                    }

                    $this->calDavBackend->updateCalendarObject(
                        $calendarId,
                        $object['uri'],
                        $vObject->serialize()
                    );

                    $context = $recurrenceId !== null ? " (occurrence {$recurrenceId})" : '';
                    $this->logger->info("RoomVox: Updated organizer event {$bookingUid}{$context} — room {$roomEmail} PARTSTAT set to {$partstat}");
                    return true;
                } catch (\Exception $e) {
                    $this->logger->error("RoomVox: Failed to update organizer event {$bookingUid}: " . $e->getMessage());
                    return false;
                }
            }
        }

        $this->logger->debug("RoomVox: Organizer event {$bookingUid} not found in calendars of {$organizerUserId}");
        return false;
    }

    /**
     * Deliver an iTIP message (iCalendar data) to the room's calendar.
     * Creates or updates the calendar object based on UID.
     */
    public function deliverToRoomCalendar(string $roomUserId, string $calendarData): bool {
        $calendarId = $this->getRoomCalendarId($roomUserId);
        if ($calendarId === null) {
            $this->logger->error("RoomVox: No calendar found for room {$roomUserId}, cannot deliver");
            return false;
        }

        try {
            $vObject = Reader::read($calendarData);
            $vEvent = $vObject->VEVENT ?? null;
            if ($vEvent === null) {
                $this->logger->error("RoomVox: No VEVENT in calendar data for delivery");
                return false;
            }

            $uid = (string)($vEvent->UID ?? '');
            if ($uid === '') {
                $this->logger->error("RoomVox: No UID in VEVENT for delivery");
                return false;
            }

            $objectUri = $uid . '.ics';

            // The organizer's "Show time as Free" is about their own calendar,
            // not the room's (issue #53).
            if ($this->markAsBusy($vObject)) {
                $calendarData = $vObject->serialize();
            }

            // Check if this event already exists (update vs create)
            // First try by expected URI, then search by UID in case it was
            // stored with a different filename (e.g. from approval flow).
            $existing = null;
            $existingUri = $objectUri;
            try {
                $existing = $this->calDavBackend->getCalendarObject($calendarId, $objectUri);
            } catch (\Throwable $e) {
                // Not found by URI
            }

            if ($existing === null) {
                // Search all objects for matching UID
                $objects = $this->calDavBackend->getCalendarObjects($calendarId);
                foreach ($objects as $obj) {
                    if (isset($obj['uid']) && $obj['uid'] === $uid) {
                        $existingUri = $obj['uri'];
                        $existing = $obj;
                        break;
                    }
                }
            }

            if ($existing !== null) {
                // Preserve Exchange sync properties from existing object
                $calendarData = $this->preserveSyncProperties($calendarId, $existingUri, $calendarData);
                $this->calDavBackend->updateCalendarObject($calendarId, $existingUri, $calendarData);
                $this->logger->info("RoomVox: Updated calendar object {$existingUri} in calendar {$calendarId}");
            } else {
                $this->calDavBackend->createCalendarObject($calendarId, $objectUri, $calendarData);
                $this->logger->info("RoomVox: Created calendar object {$objectUri} in calendar {$calendarId}");
            }

            return true;
        } catch (\Throwable $e) {
            $this->logger->error("RoomVox: Failed to deliver to room calendar: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Make a booking take the room, whatever the organizer's calendar shows.
     *
     * An organizer who books a room with "Show time as Free" sends the
     * invitation with TRANSP:TRANSPARENT, meant for their own calendar.
     * Stored as it came, the booking was skipped by the free/busy that
     * Nextcloud Calendar and CalDAV clients read, so a taken room looked
     * free; RoomVox's own conflict check does not read TRANSP, so the next
     * booking was refused all the same (issue #53).
     *
     * Every VEVENT, recurrence overrides included, that says anything other
     * than OPAQUE is set to OPAQUE. A VEVENT without TRANSP is left alone:
     * iCalendar's default is OPAQUE, and free/busy counts it as busy.
     *
     * @return bool whether anything was changed
     */
    private function markAsBusy(\Sabre\VObject\Document $vObject): bool {
        $changed = false;
        foreach ($vObject->select('VEVENT') as $vEvent) {
            if (isset($vEvent->TRANSP) && strtoupper(trim((string)$vEvent->TRANSP)) !== 'OPAQUE') {
                $vEvent->TRANSP = 'OPAQUE';
                $changed = true;
            }
        }
        return $changed;
    }

    /**
     * Make the bookings stored before issue #53 was fixed take their room.
     *
     * Only bookings that have not ended are looked at: a past booking blocks
     * nothing, and rewriting it would only make every client sync it again.
     * The database selects them, as hasConflict() does. A booking whose text
     * does not contain TRANSPARENT is not parsed at all, so a run that finds
     * nothing to do costs little; that matters because the repair step runs
     * on every upgrade. Only TRANSP is changed: organizer, attendees, PARTSTAT
     * and the Exchange sync properties stay as they are. Writing to the
     * calendar backend sends no invitations or emails.
     *
     * A booking that cannot be read or written is logged, counted and left
     * as it is, and the others are still done. Safe to run more than once:
     * a second run finds nothing to change.
     *
     * @return array{fixed: int, failed: int}
     */
    public function markBookingsBusy(string $roomUserId): array {
        $result = ['fixed' => 0, 'failed' => 0];

        $calendarId = $this->getRoomCalendarId($roomUserId);
        if ($calendarId === null) {
            return $result;
        }

        // A time range with a start and no end is answered by the database
        // alone (lastoccurence > start), without parsing every booking.
        $filters = [
            'name' => 'VCALENDAR',
            'prop-filters' => [],
            'comp-filters' => [
                [
                    'name' => 'VEVENT',
                    'is-not-defined' => false,
                    'comp-filters' => [],
                    'prop-filters' => [],
                    'time-range' => [
                        'start' => new \DateTimeImmutable('now'),
                        'end' => null,
                    ],
                ],
            ],
        ];

        foreach ($this->calDavBackend->calendarQuery($calendarId, $filters) as $uri) {
            try {
                $object = $this->calDavBackend->getCalendarObject($calendarId, $uri);
                $calendarData = $object['calendardata'] ?? '';

                // Unfold first: iCalendar breaks long lines, which could split
                // the word over two lines.
                $unfolded = preg_replace("/\r?\n[ \t]/", '', $calendarData) ?? $calendarData;
                if (stripos($unfolded, 'TRANSPARENT') === false) {
                    continue;
                }

                $vObject = Reader::read($calendarData);
                if (!$this->markAsBusy($vObject)) {
                    continue; // the word was in a title or description
                }

                $this->calDavBackend->updateCalendarObject($calendarId, $uri, $vObject->serialize());
                $result['fixed']++;
            } catch (\Throwable $e) {
                $this->logger->warning("RoomVox: could not mark booking {$uri} of {$roomUserId} as busy; it still shows the room as free: " . $e->getMessage());
                $result['failed']++;
            }
        }

        if ($result['fixed'] > 0 || $result['failed'] > 0) {
            $this->logger->info("RoomVox: {$roomUserId}: marked {$result['fixed']} bookings as busy, {$result['failed']} failed");
        }

        return $result;
    }

    /**
     * Preserve X-EXCHANGE-EVENT-ID and X-ROOMVOX-SYNC-SOURCE from an existing
     * calendar object when it is being overwritten by an iTIP update.
     */
    private function preserveSyncProperties(int $calendarId, string $uri, string $newCalendarData): string {
        $syncProps = ['X-EXCHANGE-EVENT-ID', 'X-ROOMVOX-SYNC-SOURCE'];

        try {
            $existingObj = $this->calDavBackend->getCalendarObject($calendarId, $uri);
            if ($existingObj === null || empty($existingObj['calendardata'])) {
                return $newCalendarData;
            }

            $oldVObj = Reader::read($existingObj['calendardata']);
            $oldEvent = $oldVObj->VEVENT ?? null;
            if ($oldEvent === null) {
                return $newCalendarData;
            }

            $propsToCarry = [];
            foreach ($syncProps as $prop) {
                if (isset($oldEvent->{$prop})) {
                    $propsToCarry[$prop] = (string) $oldEvent->{$prop};
                }
            }

            if (empty($propsToCarry)) {
                return $newCalendarData;
            }

            $newVObj = Reader::read($newCalendarData);
            $newEvent = $newVObj->VEVENT ?? null;
            if ($newEvent === null) {
                return $newCalendarData;
            }

            foreach ($propsToCarry as $prop => $value) {
                $newEvent->{$prop} = $value;
            }

            return $newVObj->serialize();
        } catch (\Throwable $e) {
            $this->logger->warning("RoomVox: Failed to preserve sync properties: " . $e->getMessage());
            return $newCalendarData;
        }
    }

    /**
     * Delete a booking from the room's calendar by UID.
     * Wrapper for deleteFromRoomCalendar for controller use.
     */
    public function deleteBooking(string $roomUserId, string $uid): bool {
        return $this->deleteFromRoomCalendar($roomUserId, $uid);
    }

    /**
     * Cancel a single occurrence of a recurring booking by adding EXDATE
     * to the master VEVENT and removing any RECURRENCE-ID override that
     * matches the same occurrence. The series itself stays intact.
     *
     * @param string $recurrenceId ISO 8601 datetime identifying the occurrence
     * @return bool true on success, false if not found / not recurring
     */
    public function deleteBookingOccurrence(string $roomUserId, string $uid, string $recurrenceId): bool {
        $calendarId = $this->getRoomCalendarId($roomUserId);
        if ($calendarId === null) {
            return false;
        }

        $objectUri = $uid . '.ics';

        try {
            $object = $this->calDavBackend->getCalendarObject($calendarId, $objectUri);
            if ($object === null) {
                return false;
            }

            $vObject = Reader::read($object['calendardata'] ?? '');
            $master = $this->findMasterVEvent($vObject);
            if ($master === null) {
                return false;
            }

            if (!isset($master->RRULE)) {
                $this->logger->warning("RoomVox: deleteBookingOccurrence called on non-recurring booking {$uid}");
                return false;
            }

            $masterTz = $this->extractTimezone($master->DTSTART);
            $occurrenceDt = new \DateTimeImmutable($recurrenceId, $masterTz);

            // Remove any RECURRENCE-ID override that targets this occurrence.
            foreach ($vObject->VEVENT as $sub) {
                if (!isset($sub->{'RECURRENCE-ID'})) {
                    continue;
                }
                $subDt = $sub->{'RECURRENCE-ID'}->getDateTime();
                if ($subDt->getTimestamp() === $occurrenceDt->getTimestamp()) {
                    $vObject->remove($sub);
                }
            }

            // Append to existing EXDATE property (single property, multiple values).
            $tzName = $masterTz->getName();
            if (isset($master->EXDATE)) {
                $dates = $master->EXDATE->getDateTimes();
                $dates[] = $occurrenceDt;
                $master->remove('EXDATE');
                $master->add('EXDATE', $dates, ['TZID' => $tzName]);
            } else {
                $master->add('EXDATE', $occurrenceDt, ['TZID' => $tzName]);
            }

            $this->calDavBackend->updateCalendarObject(
                $calendarId,
                $objectUri,
                $vObject->serialize()
            );

            $this->logger->info("RoomVox: Cancelled occurrence {$recurrenceId} of booking {$uid}");
            return true;
        } catch (\Throwable $e) {
            $this->logger->error("RoomVox: Failed to cancel occurrence of {$uid}: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Find the master VEVENT (the one without RECURRENCE-ID) inside a VCalendar.
     */
    private function findMasterVEvent(\Sabre\VObject\Document $vObject): ?\Sabre\VObject\Component\VEvent {
        if (!isset($vObject->VEVENT)) {
            return null;
        }
        foreach ($vObject->VEVENT as $vEvent) {
            if (!isset($vEvent->{'RECURRENCE-ID'})) {
                return $vEvent;
            }
        }
        return $vObject->VEVENT[0] ?? null;
    }

    /**
     * Find or create a RECURRENCE-ID override VEVENT for the given occurrence.
     * The new override copies SUMMARY, DTSTART/DTEND (shifted to the occurrence
     * time using the master's duration), DESCRIPTION, LOCATION and ATTENDEE
     * list from the master, so attendee-level changes target only that instance.
     */
    private function resolveOrCreateOverride(
        \Sabre\VObject\Document $vObject,
        \Sabre\VObject\Component\VEvent $master,
        string $recurrenceId
    ): ?\Sabre\VObject\Component\VEvent {
        $masterTz = $this->extractTimezone($master->DTSTART);
        $occurrenceDt = new \DateTimeImmutable($recurrenceId, $masterTz);

        foreach ($vObject->VEVENT as $sub) {
            if (!isset($sub->{'RECURRENCE-ID'})) {
                continue;
            }
            if ($sub->{'RECURRENCE-ID'}->getDateTime()->getTimestamp() === $occurrenceDt->getTimestamp()) {
                return $sub;
            }
        }

        $masterStart = $master->DTSTART ? $master->DTSTART->getDateTime() : null;
        $masterEnd = $master->DTEND ? $master->DTEND->getDateTime() : null;
        if ($masterStart === null) {
            return null;
        }

        $duration = $masterEnd !== null
            ? $masterEnd->getTimestamp() - $masterStart->getTimestamp()
            : 3600;
        $occurrenceEnd = $occurrenceDt->setTimestamp($occurrenceDt->getTimestamp() + $duration);

        $tzName = $masterTz->getName();
        $override = $vObject->add('VEVENT', [
            'UID' => (string)($master->UID ?? ''),
            'DTSTART' => $occurrenceDt,
            'DTEND' => $occurrenceEnd,
            'SUMMARY' => (string)($master->SUMMARY ?? ''),
        ]);
        $override->DTSTART['TZID'] = $tzName;
        $override->DTEND['TZID'] = $tzName;
        $override->add('RECURRENCE-ID', $occurrenceDt, ['TZID' => $tzName]);

        if (isset($master->DESCRIPTION)) {
            $override->DESCRIPTION = (string)$master->DESCRIPTION;
        }
        if (isset($master->LOCATION)) {
            $override->LOCATION = (string)$master->LOCATION;
        }
        if (isset($master->ORGANIZER)) {
            $orgValue = (string)$master->ORGANIZER;
            $override->add('ORGANIZER', $orgValue);
            foreach ($master->ORGANIZER->parameters() as $key => $param) {
                $override->ORGANIZER[$key] = (string)$param;
            }
        }
        foreach ($master->select('ATTENDEE') as $attendee) {
            $newAttendee = $override->add('ATTENDEE', (string)$attendee);
            foreach ($attendee->parameters() as $key => $param) {
                $newAttendee[$key] = (string)$param;
            }
        }

        return $override;
    }

    /**
     * Extract the timezone of a DateTime property, falling back to UTC.
     */
    private function extractTimezone(?\Sabre\VObject\Property $prop): \DateTimeZone {
        if ($prop === null) {
            return new \DateTimeZone('UTC');
        }
        try {
            return $prop->getDateTime()->getTimezone();
        } catch (\Throwable $e) {
            return new \DateTimeZone('UTC');
        }
    }

    /**
     * Delete a calendar object from the room's calendar by UID.
     */
    public function deleteFromRoomCalendar(string $roomUserId, string $uid): bool {
        $calendarId = $this->getRoomCalendarId($roomUserId);
        if ($calendarId === null) {
            return false;
        }

        $objectUri = $uid . '.ics';

        try {
            $existing = $this->calDavBackend->getCalendarObject($calendarId, $objectUri);
            if ($existing !== null) {
                $this->calDavBackend->deleteCalendarObject($calendarId, $objectUri, CalDavBackend::CALENDAR_TYPE_CALENDAR, true);
                $this->logger->info("RoomVox: Permanently deleted calendar object {$objectUri} from calendar {$calendarId}");
                return true;
            }
        } catch (\Throwable $e) {
            $this->logger->error("RoomVox: Failed to delete from room calendar: " . $e->getMessage());
        }

        return false;
    }

    /**
     * Check for conflicting bookings (local + optional Exchange).
     * Accepts optional room data for Exchange conflict checking.
     */
    public function hasConflict(string $roomUserId, \DateTimeInterface $start, \DateTimeInterface $end, ?string $excludeUid = null, ?array $room = null): bool {
        $calendarId = $this->getRoomCalendarId($roomUserId);
        if ($calendarId === null) {
            // Fail closed: when we cannot look, "no conflict" would let every
            // booking path through for a room that cannot store a booking at
            // all (issue #44).
            $this->logger->warning("RoomVox: room {$roomUserId} has no calendar; treating every slot as taken");
            return true;
        }

        // Use calendarQuery() with time-range filter: DB-level filtering on
        // firstoccurence/lastoccurence avoids loading all calendar objects.
        $filters = [
            'name' => 'VCALENDAR',
            'prop-filters' => [],
            'comp-filters' => [
                [
                    'name' => 'VEVENT',
                    'is-not-defined' => false,
                    'comp-filters' => [],
                    'prop-filters' => [],
                    'time-range' => [
                        'start' => new \DateTimeImmutable('@' . $start->getTimestamp()),
                        'end' => new \DateTimeImmutable('@' . $end->getTimestamp()),
                    ],
                ],
            ],
        ];

        // calendarQuery returns URIs only (filtered at DB level), then we fetch full objects
        $uris = $this->calDavBackend->calendarQuery($calendarId, $filters);

        foreach ($uris as $uri) {
            $fullObject = $this->calDavBackend->getCalendarObject($calendarId, $uri);
            if ($fullObject === null) {
                continue;
            }

            try {
                $vObject = Reader::read($fullObject['calendardata'] ?? '');
                $vEvent = $vObject->VEVENT ?? null;
                if ($vEvent === null) {
                    continue;
                }

                // Skip excluded UID (for updates)
                if ($excludeUid !== null && (string)($vEvent->UID ?? '') === $excludeUid) {
                    continue;
                }

                // Skip cancelled/declined events
                $status = (string)($vEvent->STATUS ?? '');
                if ($status === 'CANCELLED') {
                    continue;
                }

                // For recurring events, expand RRULE and check each occurrence
                // that falls within the query window (issue #8). Comparing
                // only the master DTSTART/DTEND misses conflicts on later
                // occurrences. EventIterator natively respects RRULE, EXDATE
                // and RECURRENCE-ID overrides.
                if (isset($vEvent->RRULE)) {
                    try {
                        $iter = new \Sabre\VObject\Recur\EventIterator($vObject, (string)($vEvent->UID ?? ''));
                        $safety = 0;
                        while ($iter->valid() && $safety < 10000) {
                            $occStart = $iter->getDtStart();
                            $occEnd = $iter->getDtEnd();
                            if ($occStart >= $end) {
                                break; // past the query window
                            }
                            if ($occEnd !== null && $occEnd > $start && $occStart < $end) {
                                return true;
                            }
                            $iter->next();
                            $safety++;
                        }
                        continue;
                    } catch (\Exception $e) {
                        $this->logger->warning("EventIterator failed in hasConflict for {$uri}: " . $e->getMessage());
                        // Fall through to master-event comparison as a safe fallback.
                    }
                }

                $eventStart = $vEvent->DTSTART ? $vEvent->DTSTART->getDateTime() : null;
                $eventEnd = $vEvent->DTEND ? $vEvent->DTEND->getDateTime() : null;

                if ($eventStart === null || $eventEnd === null) {
                    continue;
                }

                // Check overlap: events overlap if start < eventEnd AND end > eventStart
                if ($start < $eventEnd && $end > $eventStart) {
                    return true;
                }
            } catch (\Exception $e) {
                continue;
            }
        }

        // Also check Exchange if configured and room data provided
        if ($room !== null && $this->exchangeSyncService !== null) {
            try {
                if ($this->exchangeSyncService->hasExchangeConflict($room, $start, $end, $excludeUid)) {
                    return true;
                }
            } catch (\Throwable $e) {
                $this->logger->warning("Exchange conflict check failed (falling back to local-only): " . $e->getMessage());
            }
        }

        return false;
    }

    /**
     * The occurrences of a booking that conflict with what is in the room.
     *
     * The local calendar is asked per occurrence, which is a database query
     * each. Exchange is asked once for the whole span of the booking, since a
     * Graph call per date would take a daily series to hundreds of calls while
     * the calendar client waits (issue #46). As in hasConflict(), an
     * unreachable Exchange does not block the booking.
     *
     * @param list<array{0: \DateTimeInterface, 1: \DateTimeInterface}> $occurrences
     * @return list<array{0: \DateTimeInterface, 1: \DateTimeInterface}>
     */
    public function findConflicts(string $roomUserId, array $occurrences, ?string $excludeUid = null, ?array $room = null): array {
        if ($occurrences === []) {
            return [];
        }

        $exchangeBusy = [];
        if ($room !== null && $this->exchangeSyncService !== null) {
            $first = \DateTimeImmutable::createFromInterface(min(array_map(fn (array $o) => $o[0], $occurrences)));
            $last = \DateTimeImmutable::createFromInterface(max(array_map(fn (array $o) => $o[1], $occurrences)));
            // Graph allows a calendarView window of five years at most, and
            // long windows time out; a failed window would drop the Exchange
            // check for the whole series. Ask a year at a time.
            for ($from = $first; $from < $last; $from = $to) {
                $to = min($from->modify('+1 year'), $last);
                try {
                    $busy = $this->exchangeSyncService->exchangeBusyIntervals($room, $from, $to, $excludeUid);
                } catch (\Throwable $e) {
                    $busy = null;
                }
                if ($busy === null) {
                    $this->logger->warning("Exchange conflict check failed for {$from->format('c')} – {$to->format('c')} (falling back to local-only)");
                    continue;
                }
                array_push($exchangeBusy, ...$busy);
            }
        }

        $conflicts = [];
        foreach ($occurrences as $occurrence) {
            [$start, $end] = $occurrence;
            $clashesOnExchange = false;
            foreach ($exchangeBusy as [$busyStart, $busyEnd]) {
                if ($start < $busyEnd && $end > $busyStart) {
                    $clashesOnExchange = true;
                    break;
                }
            }
            if ($clashesOnExchange || $this->hasConflict($roomUserId, $start, $end, $excludeUid)) {
                $conflicts[] = $occurrence;
            }
        }

        return $conflicts;
    }

    /**
     * Get the internal calendar ID for a room's user principal
     * Used for provisioning only.
     */
    public function getCalendarId(string $roomUserId): ?int {
        $principalUri = 'principals/users/' . $roomUserId;
        $calendars = $this->calDavBackend->getCalendarsForUser($principalUri);

        $targetUri = 'room-' . $roomUserId;

        foreach ($calendars as $calendar) {
            if (($calendar['uri'] ?? '') === $targetUri && !self::isTrashed($calendar)) {
                return (int)$calendar['id'];
            }
        }

        return null;
    }

    /**
     * Is this calendar in Nextcloud's trashbin?
     *
     * getCalendarsForUser() returns trashed calendars as well, marked with a
     * deleted-at property. A room whose only calendar is in the trashbin has
     * no calendar: counting it made such a room look healthy, and could serve
     * bookings of the room that was deleted before it (issue #44).
     */
    private static function isTrashed(array $calendar): bool {
        return !empty($calendar['{http://nextcloud.com/ns}deleted-at']);
    }

    /**
     * Get the internal calendar ID for a room via calendar-rooms principal.
     * NC scheduling delivers events to principals/calendar-rooms/roomvox-<roomId>,
     * not to the user principal.
     */
    public function getRoomCalendarId(string $roomUserId): ?int {
        // Extract room ID from userId (rb_testroom → testroom)
        $roomId = str_starts_with($roomUserId, 'rb_') ? substr($roomUserId, 3) : $roomUserId;
        $principalUri = 'principals/calendar-rooms/roomvox-' . $roomId;

        $calendars = $this->calDavBackend->getCalendarsForUser($principalUri);

        foreach ($calendars as $calendar) {
            if (self::isTrashed($calendar)) {
                continue;
            }
            return (int)$calendar['id'];
        }

        // No fallback to the calendar RoomVox used to provision under the
        // room's user principal: reading one calendar and then another split
        // a room's bookings between them (see provisionCalendar()).
        return null;
    }

    /**
     * Publish or remove a VAVAILABILITY object on the room's calendar.
     * CalDAV clients (Apple Calendar, Outlook) use this to show
     * when the room is available for booking.
     */
    public function publishAvailability(string $roomUserId, array $room): void {
        $calendarId = $this->getRoomCalendarId($roomUserId);
        if ($calendarId === null) {
            $this->logger->warning("RoomVox: No calendar found for {$roomUserId}, cannot publish availability");
            return;
        }

        $objectUri = 'room-availability.ics';
        $rules = $room['availabilityRules'] ?? [];
        $enabled = !empty($rules['enabled']) && !empty($rules['rules']);

        try {
            $existing = null;
            try {
                $existing = $this->calDavBackend->getCalendarObject($calendarId, $objectUri);
            } catch (\Throwable $e) {
                // Not found
            }

            if (!$enabled) {
                // Remove availability object if it exists
                if ($existing !== null) {
                    $this->calDavBackend->deleteCalendarObject($calendarId, $objectUri);
                    $this->logger->info("RoomVox: Removed VAVAILABILITY for {$roomUserId}");
                }
                return;
            }

            // Build VAVAILABILITY iCalendar data
            $icsData = $this->buildVAvailability($room);

            if ($existing !== null) {
                $this->calDavBackend->updateCalendarObject($calendarId, $objectUri, $icsData);
                $this->logger->info("RoomVox: Updated VAVAILABILITY for {$roomUserId}");
            } else {
                $this->calDavBackend->createCalendarObject($calendarId, $objectUri, $icsData);
                $this->logger->info("RoomVox: Published VAVAILABILITY for {$roomUserId}");
            }
        } catch (\Throwable $e) {
            $this->logger->error("RoomVox: Failed to publish availability for {$roomUserId}: " . $e->getMessage());
        }
    }

    /**
     * Build a VCALENDAR with VAVAILABILITY component from room availability rules.
     */
    private function buildVAvailability(array $room): string {
        $dayMap = [0 => 'SU', 1 => 'MO', 2 => 'TU', 3 => 'WE', 4 => 'TH', 5 => 'FR', 6 => 'SA'];
        $rules = $room['availabilityRules']['rules'] ?? [];
        $roomEmail = $room['email'] ?? '';

        $lines = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//RoomVox//Room Availability//EN',
            'BEGIN:VAVAILABILITY',
        ];

        if ($roomEmail !== '') {
            $lines[] = 'ORGANIZER:mailto:' . $roomEmail;
        }

        // DTSTART far in the past so it covers all recurring instances
        $lines[] = 'DTSTART:20240101T000000Z';

        foreach ($rules as $rule) {
            $days = $rule['days'] ?? [];
            $startTime = $rule['startTime'] ?? '08:00';
            $endTime = $rule['endTime'] ?? '18:00';

            if (empty($days)) {
                continue;
            }

            // Map day numbers to BYDAY codes
            $byDay = [];
            foreach ($days as $day) {
                if (isset($dayMap[$day])) {
                    $byDay[] = $dayMap[$day];
                }
            }

            $startFormatted = str_replace(':', '', $startTime) . '00';
            $endFormatted = str_replace(':', '', $endTime) . '00';

            $lines[] = 'BEGIN:AVAILABLE';
            $lines[] = 'DTSTART;TZID=Europe/Amsterdam:20240101T' . $startFormatted;
            $lines[] = 'DTEND;TZID=Europe/Amsterdam:20240101T' . $endFormatted;
            $lines[] = 'RRULE:FREQ=WEEKLY;BYDAY=' . implode(',', $byDay);
            $lines[] = 'SUMMARY:Available';
            $lines[] = 'END:AVAILABLE';
        }

        $lines[] = 'END:VAVAILABILITY';
        $lines[] = 'END:VCALENDAR';

        return implode("\r\n", $lines) . "\r\n";
    }

    /**
     * Resolve a free-form organizer input (NC user ID or email) to an
     * `['email' => string, 'cn' => string|null]` identity, or null when no
     * usable email can be determined.
     *
     * Mirrors the NC-user-resolution logic from SchedulingPlugin::buildOrganizerFromCalendarOwner
     * so both the iTIP and the API booking paths emit the same ORGANIZER.
     */
    public function resolveOrganizerIdentity(string $input): ?array {
        $input = trim($input);
        if ($input === '') {
            return null;
        }

        if (filter_var($input, FILTER_VALIDATE_EMAIL)) {
            $cn = null;
            $matches = $this->userManager->getByEmail($input);
            if (count($matches) === 1) {
                $displayName = $matches[0]->getDisplayName();
                if ($displayName !== '' && strtolower($displayName) !== strtolower($input)) {
                    $cn = $displayName;
                }
            }
            return ['email' => $input, 'cn' => $cn];
        }

        $user = $this->userManager->get($input);
        if ($user === null) {
            return null;
        }
        $email = $user->getEMailAddress();
        if ($email === null || $email === '') {
            return null;
        }
        $displayName = $user->getDisplayName();
        return [
            'email' => $email,
            'cn' => $displayName !== '' && strtolower($displayName) !== strtolower($email) ? $displayName : null,
        ];
    }

    /**
     * Create a new booking in the room's calendar
     *
     * @param string $roomUserId The room's service account user ID
     * @param array $data Booking data with keys: summary, start, end, description, organizer, roomEmail, autoAccept
     * @return string The UID of the created event
     */
    public function createBooking(string $roomUserId, array $data): string {
        $calendarId = $this->getRoomCalendarId($roomUserId);
        if ($calendarId === null) {
            throw new \Exception("No calendar found for room: {$roomUserId}");
        }

        $uid = $this->generateUid();
        $objectUri = $uid . '.ics';

        /** @var \DateTime $start */
        $start = $data['start'];
        /** @var \DateTime $end */
        $end = $data['end'];

        $summary = $data['summary'] ?? 'Booking';
        $description = $data['description'] ?? '';
        $organizer = $data['organizer'] ?? '';
        $roomEmail = $data['roomEmail'] ?? '';
        $autoAccept = $data['autoAccept'] ?? false;

        // The `Z` suffix declares UTC, so the instant has to be converted
        // first: a request for 09:00+02:00 was written as 09:00Z, i.e. two
        // hours late (issue #45). Converting copies keeps the caller's
        // DateTime untouched, since the controller still echoes it back.
        $utc = new \DateTimeZone('UTC');
        $startUtc = \DateTimeImmutable::createFromInterface($start)->setTimezone($utc);
        $endUtc = \DateTimeImmutable::createFromInterface($end)->setTimezone($utc);

        // Build iCalendar data
        $icsLines = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//RoomVox//Room Booking//EN',
            'BEGIN:VEVENT',
            'UID:' . $uid,
            'DTSTAMP:' . gmdate('Ymd\THis\Z'),
            'DTSTART:' . $startUtc->format('Ymd\THis\Z'),
            'DTEND:' . $endUtc->format('Ymd\THis\Z'),
            'SUMMARY:' . $this->escapeIcsText($summary),
        ];

        if ($description !== '') {
            $icsLines[] = 'DESCRIPTION:' . $this->escapeIcsText($description);
        }

        if ($organizer !== '') {
            $identity = $this->resolveOrganizerIdentity($organizer);
            if ($identity !== null) {
                $cnPart = $identity['cn'] !== null
                    ? ';CN=' . $this->escapeIcsText($identity['cn'])
                    : '';
                $icsLines[] = 'ORGANIZER' . $cnPart . ':mailto:' . $identity['email'];
            } else {
                $this->logger->debug("RoomVox: No resolvable organizer for booking ({$organizer}) — ORGANIZER property omitted");
            }
        }

        // Add room as attendee
        if ($roomEmail !== '') {
            $partstat = $autoAccept ? 'ACCEPTED' : 'TENTATIVE';
            $icsLines[] = 'ATTENDEE;CUTYPE=ROOM;PARTSTAT=' . $partstat . ';CN=Room:mailto:' . $roomEmail;
        }

        // Set status based on auto-accept
        $icsLines[] = 'STATUS:' . ($autoAccept ? 'CONFIRMED' : 'TENTATIVE');

        $icsLines[] = 'END:VEVENT';
        $icsLines[] = 'END:VCALENDAR';

        $icsData = implode("\r\n", $icsLines) . "\r\n";

        try {
            $this->calDavBackend->createCalendarObject($calendarId, $objectUri, $icsData);
            $this->logger->info("RoomVox: Created booking {$uid} in calendar for {$roomUserId}");
            return $uid;
        } catch (\Throwable $e) {
            $this->logger->error("RoomVox: Failed to create booking: " . $e->getMessage());
            throw $e;
        }
    }

    /**
     * Update the times of an existing booking
     *
     * @param string $roomUserId The room's service account user ID
     * @param string $uid The UID of the event to update
     * @param \DateTime $start New start time
     * @param \DateTime $end New end time
     * @return bool True if successful
     */
    public function updateBookingTimes(string $roomUserId, string $uid, \DateTime $start, \DateTime $end): bool {
        $calendarId = $this->getRoomCalendarId($roomUserId);
        if ($calendarId === null) {
            return false;
        }

        $objectUri = $uid . '.ics';

        try {
            $existing = $this->calDavBackend->getCalendarObject($calendarId, $objectUri);
            if ($existing === null) {
                $this->logger->warning("RoomVox: Booking not found: {$uid}");
                return false;
            }

            $calendarData = $existing['calendardata'] ?? '';
            $vObject = Reader::read($calendarData);
            $vEvent = $vObject->VEVENT ?? null;

            if ($vEvent === null) {
                return false;
            }

            // Update times
            $vEvent->DTSTART = $start;
            $vEvent->DTEND = $end;
            $vEvent->DTSTAMP = new \DateTime('now', new \DateTimeZone('UTC'));

            $this->calDavBackend->updateCalendarObject($calendarId, $objectUri, $vObject->serialize());
            $this->logger->info("RoomVox: Updated booking times for {$uid}");
            return true;
        } catch (\Throwable $e) {
            $this->logger->error("RoomVox: Failed to update booking times: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Get a single booking by its UID
     *
     * @param string $roomUserId The room's service account user ID
     * @param string $uid The UID of the event
     * @return array|null The booking data or null if not found
     */
    public function getBookingByUid(string $roomUserId, string $uid): ?array {
        $calendarId = $this->getRoomCalendarId($roomUserId);
        if ($calendarId === null) {
            return null;
        }

        $objectUri = $uid . '.ics';

        try {
            $object = $this->calDavBackend->getCalendarObject($calendarId, $objectUri);
            if ($object === null) {
                return null;
            }

            $calendarData = $object['calendardata'] ?? '';
            $vObject = Reader::read($calendarData);
            $vEvent = $vObject->VEVENT ?? null;

            if ($vEvent === null) {
                return null;
            }

            // Extract organizer
            $organizer = '';
            $organizerEmail = '';
            $organizerName = '';
            if ($vEvent->ORGANIZER) {
                $organizer = RoomService::stripMailto((string)$vEvent->ORGANIZER);
                $organizerEmail = strtolower($organizer);
                $organizerName = isset($vEvent->ORGANIZER['CN']) ? (string)$vEvent->ORGANIZER['CN'] : $organizer;
            }

            // Extract room attendee email (first ATTENDEE with CUTYPE=ROOM)
            $roomEmail = '';
            foreach ($vEvent->select('ATTENDEE') as $attendee) {
                $cutype = isset($attendee['CUTYPE']) ? (string)$attendee['CUTYPE'] : '';
                if ($cutype === 'ROOM') {
                    $roomEmail = strtolower(RoomService::stripMailto((string)$attendee));
                    break;
                }
            }

            return [
                'uid' => (string)($vEvent->UID ?? ''),
                'uri' => $objectUri,
                'calendarId' => $calendarId,
                'isRecurring' => isset($vEvent->RRULE),
                'summary' => (string)($vEvent->SUMMARY ?? ''),
                'description' => (string)($vEvent->DESCRIPTION ?? ''),
                'dtstart' => $vEvent->DTSTART ? $vEvent->DTSTART->getDateTime()->format('c') : null,
                'dtend' => $vEvent->DTEND ? $vEvent->DTEND->getDateTime()->format('c') : null,
                'wallClock' => self::isWallClock($vEvent->DTSTART),
                'allDay' => self::isDateOnly($vEvent->DTSTART),
                'organizer' => $organizer,
                'organizerEmail' => $organizerEmail,
                'organizerName' => $organizerName,
                'roomEmail' => $roomEmail,
                'status' => (string)($vEvent->STATUS ?? ''),
                'partstat' => $this->extractRoomPartstat($vEvent, $this->getRoomEmail($roomUserId), $organizerEmail),
            ];
        } catch (\Throwable $e) {
            $this->logger->warning("RoomVox: Failed to get booking {$uid}: " . $e->getMessage());
            return null;
        }
    }

    /**
     * Generate a unique ID for calendar events
     */
    private function generateUid(): string {
        return sprintf(
            '%s-%s@roomvox',
            bin2hex(random_bytes(8)),
            time()
        );
    }

    /**
     * Escape text for iCalendar format
     */
    private function escapeIcsText(string $text): string {
        return str_replace(
            ['\\', "\n", ';', ','],
            ['\\\\', '\\n', '\\;', '\\,'],
            $text
        );
    }

}
