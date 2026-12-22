<?php

declare(strict_types=1);

namespace OCA\RoomVox\Tests\Unit\Service;

use OCA\DAV\CalDAV\CalDavBackend;
use OCA\RoomVox\Service\CalDAVService;
use OCA\RoomVox\Service\RoomService;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Component\VEvent;
use Sabre\VObject\Property;
use Sabre\VObject\Reader;

/**
 * getBookingByUid() reports the room's own PARTSTAT, which tells a re-sent
 * non-significant REQUEST apart from a new booking (issue #70).
 */
class CalDAVServiceBookingPartstatTest extends TestCase {
	private CalDAVService $service;
	private CalDavBackend $calDavBackend;

	protected function setUp(): void {
		$this->calDavBackend = $this->createMock(CalDavBackend::class);
		$this->calDavBackend->method('getCalendarsForUser')->willReturn([['id' => 1, 'uri' => 'personal']]);
		$this->service = new CalDAVService(
			$this->calDavBackend,
			$this->createMock(IUserManager::class),
			$this->createMock(LoggerInterface::class),
		);
		$roomService = $this->createMock(RoomService::class);
		$roomService->method('getRoomByUserId')->willReturn(['id' => 'room1', 'email' => 'room1@example.com']);
		$this->service->setRoomService($roomService);
	}

	protected function tearDown(): void {
		Reader::setTestParser(null);
	}

	private function attendee(string $email, string $partstat, string $cutype): Property {
		$attendee = new Property('mailto:' . $email);
		$attendee['PARTSTAT'] = $partstat;
		$attendee['CUTYPE'] = $cutype;
		return $attendee;
	}

	public function testReturnsTheOwningRoomsPartstat(): void {
		$vEvent = new VEvent();
		$vEvent->UID = new Property('booking-1');
		$vEvent->ORGANIZER = new Property('mailto:organizer@example.com');
		// Another room's attendee comes first; the owning room's status must win.
		$vEvent->addChild('ATTENDEE', $this->attendee('roomb@example.com', 'DECLINED', 'ROOM'));
		$vEvent->addChild('ATTENDEE', $this->attendee('room1@example.com', 'TENTATIVE', 'ROOM'));
		$vCalendar = new VCalendar();
		$vCalendar->VEVENT = $vEvent;

		$this->calDavBackend->method('getCalendarObject')->willReturn(['calendardata' => 'ics']);
		Reader::setTestParser(fn () => $vCalendar);

		$booking = $this->service->getBookingByUid('rb_room1', 'booking-1');

		$this->assertSame('TENTATIVE', $booking['partstat']);
	}

	public function testReturnsNullForMissingBooking(): void {
		$this->calDavBackend->method('getCalendarObject')->willReturn(null);

		$this->assertNull($this->service->getBookingByUid('rb_room1', 'missing'));
	}
}
