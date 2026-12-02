<?php

declare(strict_types=1);

namespace OCA\RoomVox\Tests\Unit\Service;

use OCA\DAV\CalDAV\CalDavBackend;
use OCA\RoomVox\Service\CalDAVService;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Component\VEvent;
use Sabre\VObject\Property;
use Sabre\VObject\Reader;

/**
 * Regression tests for issue #53: a booking takes the room even when the
 * organizer booked it with "Show time as Free" (TRANSP:TRANSPARENT).
 *
 * With TRANSPARENT copied into the room calendar, free/busy skipped the
 * booking and showed a taken room as free, while RoomVox's conflict check
 * refused the next booking all the same.
 */
class CalDAVServiceBusyTest extends TestCase {
    private const CALENDAR_ID = 7;

    /** What the Document stub serializes to; differs from every input below. */
    private const SERIALIZED = "BEGIN:VCALENDAR\r\nEND:VCALENDAR\r\n";

    private CalDAVService $service;
    private CalDavBackend $calDavBackend;

    protected function setUp(): void {
        $this->calDavBackend = $this->createMock(CalDavBackend::class);
        $this->service = new CalDAVService(
            $this->calDavBackend,
            $this->createMock(IUserManager::class),
            $this->createMock(LoggerInterface::class),
        );
        Reader::setTestParser(null);
    }

    protected function tearDown(): void {
        Reader::setTestParser(null);
    }

    private function withRoomCalendar(): void {
        $this->calDavBackend->method('getCalendarsForUser')
            ->willReturn([['id' => self::CALENDAR_ID, 'uri' => 'calendar']]);
    }

    /**
     * A booking as the Reader stub returns it: a master VEVENT and,
     * optionally, recurrence overrides; null leaves TRANSP out.
     */
    private static function booking(?string $masterTransp, ?string ...$overrideTransps): VCalendar {
        $vCalendar = new VCalendar();
        $vCalendar->VEVENT = self::vEvent($masterTransp);
        foreach ($overrideTransps as $transp) {
            $vCalendar->addChild('VEVENT', self::vEvent($transp));
        }
        return $vCalendar;
    }

    private static function vEvent(?string $transp): VEvent {
        $vEvent = new VEvent();
        $vEvent->UID = new Property('booking-1');
        if ($transp !== null) {
            $vEvent->TRANSP = new Property($transp);
        }
        return $vEvent;
    }

    /** @return list<string|null> TRANSP of each VEVENT, null where absent */
    private static function transps(VCalendar $vCalendar): array {
        return array_map(
            fn ($vEvent) => isset($vEvent->TRANSP) ? (string)$vEvent->TRANSP : null,
            $vCalendar->select('VEVENT'),
        );
    }

    // --- New and updated bookings -----------------------------------------

    /**
     * "Show time as Free" on a series with an override: every VEVENT is
     * stored as OPAQUE, and the changed text is what gets written.
     */
    public function testNewBookingMarkedFreeIsStoredAsBusy(): void {
        $this->withRoomCalendar();
        $booking = self::booking('TRANSPARENT', 'TRANSPARENT');
        Reader::setTestParser(fn () => $booking);

        $this->calDavBackend->expects($this->once())->method('createCalendarObject')
            ->with(self::CALENDAR_ID, 'booking-1.ics', self::SERIALIZED);

        $this->assertTrue($this->service->deliverToRoomCalendar('rb_room', 'organizer data'));
        $this->assertSame(['OPAQUE', 'OPAQUE'], self::transps($booking));
    }

    /** An override marked free in a series that is busy is caught too. */
    public function testOverrideMarkedFreeIsStoredAsBusy(): void {
        $this->withRoomCalendar();
        $booking = self::booking('OPAQUE', 'TRANSPARENT');
        Reader::setTestParser(fn () => $booking);

        $this->calDavBackend->expects($this->once())->method('createCalendarObject')
            ->with(self::CALENDAR_ID, 'booking-1.ics', self::SERIALIZED);

        $this->service->deliverToRoomCalendar('rb_room', 'organizer data');
        $this->assertSame(['OPAQUE', 'OPAQUE'], self::transps($booking));
    }

    /**
     * Bookings that already take the room are written exactly as they came:
     * no TRANSP is added where there was none (iCalendar's default is busy),
     * and the text is not serialized again.
     *
     * @dataProvider busyAlready
     */
    public function testBusyBookingIsStoredUnchanged(?string $transp): void {
        $this->withRoomCalendar();
        $booking = self::booking($transp);
        Reader::setTestParser(fn () => $booking);

        $this->calDavBackend->expects($this->once())->method('createCalendarObject')
            ->with(self::CALENDAR_ID, 'booking-1.ics', 'organizer data');

        $this->service->deliverToRoomCalendar('rb_room', 'organizer data');
        $this->assertSame([$transp], self::transps($booking));
    }

    public static function busyAlready(): array {
        return [
            'no TRANSP' => [null],
            'OPAQUE' => ['OPAQUE'],
            'opaque in lower case' => ['opaque'],
        ];
    }

    /**
     * An organizer who switches an accepted booking to "Free" sends a new
     * REQUEST; the room's copy stays busy.
     */
    public function testUpdateToFreeKeepsTheRoomBusy(): void {
        $this->withRoomCalendar();
        $this->calDavBackend->method('getCalendarObject')
            ->willReturn(['uri' => 'booking-1.ics', 'calendardata' => 'stored data']);
        $update = self::booking('TRANSPARENT');
        Reader::setTestParser(fn (string $data) => $data === 'organizer update' ? $update : self::booking('OPAQUE'));

        $this->calDavBackend->expects($this->never())->method('createCalendarObject');
        $this->calDavBackend->expects($this->once())->method('updateCalendarObject')
            ->with(self::CALENDAR_ID, 'booking-1.ics', self::SERIALIZED);

        $this->assertTrue($this->service->deliverToRoomCalendar('rb_room', 'organizer update'));
        $this->assertSame(['OPAQUE'], self::transps($update));
    }

    // --- Bookings stored before the fix -----------------------------------

    /**
     * Only bookings that have not ended are asked for, and with a time range
     * the database answers alone: a start, no end, no property filters.
     */
    public function testAsksOnlyForBookingsThatHaveNotEnded(): void {
        $this->withRoomCalendar();
        $filters = null;
        $this->calDavBackend->expects($this->once())->method('calendarQuery')
            ->willReturnCallback(function (int $calendarId, array $f) use (&$filters) {
                $filters = $f;
                return [];
            });

        $before = time();
        $result = $this->service->markBookingsBusy('rb_room');

        $this->assertSame(['fixed' => 0, 'failed' => 0], $result);
        $this->assertSame([], $filters['prop-filters']);
        $vevent = $filters['comp-filters'][0];
        $this->assertSame('VEVENT', $vevent['name']);
        $this->assertSame([], $vevent['prop-filters']);
        $this->assertSame([], $vevent['comp-filters']);
        $this->assertNull($vevent['time-range']['end']);
        $this->assertInstanceOf(\DateTimeInterface::class, $vevent['time-range']['start']);
        $this->assertGreaterThanOrEqual($before, $vevent['time-range']['start']->getTimestamp());
        $this->assertLessThanOrEqual(time(), $vevent['time-range']['start']->getTimestamp());
    }

    public function testRoomWithoutCalendarIsLeftAlone(): void {
        $this->calDavBackend->method('getCalendarsForUser')->willReturn([]);
        $this->calDavBackend->expects($this->never())->method('calendarQuery');

        $this->assertSame(['fixed' => 0, 'failed' => 0], $this->service->markBookingsBusy('rb_room'));
    }

    /**
     * Bookings without the word are not even parsed; the word in a title
     * only is parsed but not written; a line folded through the word is
     * found; and one booking that cannot be written does not stop the rest.
     */
    public function testRewritesOnlyBookingsMarkedFree(): void {
        $this->withRoomCalendar();
        $stored = [
            'plain.ics' => "BEGIN:VEVENT\r\nUID:plain\r\nEND:VEVENT\r\n",
            'free.ics' => "BEGIN:VEVENT\r\nUID:free\r\nTRANSP:TRANSPARENT\r\nEND:VEVENT\r\n",
            'folded.ics' => "BEGIN:VEVENT\r\nUID:folded\r\nTRANSP:TRANS\r\n PARENT\r\nEND:VEVENT\r\n",
            'title.ics' => "BEGIN:VEVENT\r\nUID:title\r\nSUMMARY:Transparent glass\r\nEND:VEVENT\r\n",
            'unwritable.ics' => "BEGIN:VEVENT\r\nUID:unwritable\r\nTRANSP:TRANSPARENT\r\nEND:VEVENT\r\n",
            'last.ics' => "BEGIN:VEVENT\r\nUID:last\r\ntransp:transparent\r\nEND:VEVENT\r\n",
        ];
        $this->calDavBackend->method('calendarQuery')->willReturn(array_keys($stored));
        $this->calDavBackend->method('getCalendarObject')
            ->willReturnCallback(fn (int $id, string $uri) => ['uri' => $uri, 'calendardata' => $stored[$uri]]);

        $parsed = [];
        Reader::setTestParser(function (string $data) use ($stored, &$parsed) {
            $uri = array_search($data, $stored, true);
            $parsed[] = $uri;
            return self::booking($uri === 'title.ics' ? null : 'TRANSPARENT');
        });

        $written = [];
        $this->calDavBackend->method('updateCalendarObject')
            ->willReturnCallback(function (int $id, string $uri, string $data) use (&$written) {
                if ($uri === 'unwritable.ics') {
                    throw new \RuntimeException('database gone away');
                }
                $this->assertSame(self::SERIALIZED, $data);
                $written[] = $uri;
            });

        $result = $this->service->markBookingsBusy('rb_room');

        $this->assertSame(['fixed' => 3, 'failed' => 1], $result);
        $this->assertSame(['free.ics', 'folded.ics', 'last.ics'], $written);
        $this->assertNotContains('plain.ics', $parsed);
    }

    /** A booking that cannot be parsed is counted and skipped. */
    public function testUnreadableBookingIsCountedAndSkipped(): void {
        $this->withRoomCalendar();
        $this->calDavBackend->method('calendarQuery')->willReturn(['broken.ics', 'free.ics']);
        $this->calDavBackend->method('getCalendarObject')
            ->willReturnCallback(fn (int $id, string $uri) => ['uri' => $uri, 'calendardata' => "TRANSP:TRANSPARENT {$uri}"]);
        Reader::setTestParser(function (string $data) {
            if (str_contains($data, 'broken')) {
                throw new \RuntimeException('not iCalendar');
            }
            return self::booking('TRANSPARENT');
        });
        $this->calDavBackend->expects($this->once())->method('updateCalendarObject')
            ->with(self::CALENDAR_ID, 'free.ics', self::SERIALIZED);

        $this->assertSame(['fixed' => 1, 'failed' => 1], $this->service->markBookingsBusy('rb_room'));
    }
}
