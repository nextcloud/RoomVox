<?php

declare(strict_types=1);

namespace OCA\RoomVox\Tests\Unit\Dav;

use OCA\RoomVox\Dav\SchedulingPlugin;
use OCA\RoomVox\Service\CalDAVService;
use OCA\RoomVox\Service\Exchange\ExchangeSyncService;
use OCA\RoomVox\Service\MailService;
use OCA\RoomVox\Service\PermissionService;
use OCA\RoomVox\Service\RoomService;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Component\VEvent;
use Sabre\VObject\ITip;
use Sabre\VObject\Property;

/**
 * Tests for non-significant iTIP REQUESTs (issue #70): a REQUEST that Sabre
 * marks as not significant, e.g. re-sent after another attendee replied, must
 * not confirm or re-request an existing booking again.
 */
class SchedulingPluginNonSignificantRequestTest extends TestCase {
	private RoomService $roomService;
	private PermissionService $permissionService;
	private CalDAVService $calDAVService;
	private bool $deliverOk = true;
	private MailService $mailService;

	private array $testRoom = [
		'id' => 'room1',
		'userId' => 'rb_room1',
		'name' => 'Conference Room',
		'email' => 'room1@example.com',
		'autoAccept' => true,
		'active' => true,
		'availabilityRules' => ['enabled' => false, 'rules' => []],
		'maxBookingHorizon' => 0,
	];

	protected function setUp(): void {
		$this->roomService = $this->createMock(RoomService::class);
		$this->roomService->method('isRoomPrincipal')->willReturn(true);
		$this->roomService->method('getRoomIdByPrincipal')->willReturn('room1');
		$this->roomService->method('getRoom')->willReturn($this->testRoom);

		$this->permissionService = $this->createMock(PermissionService::class);
		$this->permissionService->method('getEffectivePermissions')->willReturn([
			'viewers' => [], 'bookers' => [], 'managers' => [],
		]);

		$this->calDAVService = $this->createMock(CalDAVService::class);
		$this->calDAVService->method('getRoomCalendarId')->willReturn(1);
		$this->calDAVService->method('findConflicts')->willReturn([]);
		$this->calDAVService->method('deliverToRoomCalendar')->willReturnCallback(fn () => $this->deliverOk);

		$this->mailService = $this->createMock(MailService::class);
	}

	private function plugin(): SchedulingPlugin {
		return new SchedulingPlugin(
			$this->roomService,
			$this->permissionService,
			$this->calDAVService,
			$this->mailService,
			$this->createMock(ExchangeSyncService::class),
			$this->createMock(IUserManager::class),
			$this->createMock(LoggerInterface::class),
		);
	}

	private function buildRequest(bool $significantChange): ITip\Message {
		$vEvent = new VEvent();
		$vEvent->DTSTART = new Property(new \DateTimeImmutable('2026-02-20 10:00:00'));
		$vEvent->DTEND = new Property(new \DateTimeImmutable('2026-02-20 11:00:00'));
		$vEvent->UID = new Property('test-booking-uid');
		$vEvent->SUMMARY = new Property('Test Booking');
		$room = new Property('mailto:room1@example.com');
		$room['CUTYPE'] = 'ROOM';
		$room['PARTSTAT'] = 'NEEDS-ACTION';
		$vEvent->addChild('ATTENDEE', $room);

		$vCalendar = new VCalendar();
		$vCalendar->VEVENT = $vEvent;

		$message = new ITip\Message();
		$message->method = 'REQUEST';
		$message->sender = 'principals/users/testuser';
		$message->recipient = 'mailto:room1@example.com';
		$message->message = $vCalendar;
		$message->significantChange = $significantChange;

		return $message;
	}

	private function roomPartstat(ITip\Message $message): ?string {
		foreach ($message->message->VEVENT->select('ATTENDEE') as $attendee) {
			if ((string)$attendee === 'mailto:room1@example.com') {
				return $attendee['PARTSTAT'];
			}
		}
		return null;
	}

	public static function existingStatusProvider(): array {
		return [
			'accepted booking' => ['ACCEPTED'],
			'pending booking' => ['TENTATIVE'],
		];
	}

	#[DataProvider('existingStatusProvider')]
	public function testNonSignificantRequestKeepsStatusWithoutMail(string $existing): void {
		$this->calDAVService->method('getBookingByUid')
			->with('rb_room1', 'test-booking-uid')
			->willReturn(['uid' => 'test-booking-uid', 'partstat' => $existing]);
		$this->mailService->expects($this->never())->method('sendAccepted');
		$this->mailService->expects($this->never())->method('notifyManagers');

		$message = $this->buildRequest(false);
		$this->assertFalse($this->plugin()->handleScheduleRequest($message));

		$this->assertSame('1.2', $message->scheduleStatus);
		$this->assertSame($existing, $this->roomPartstat($message));
	}

	public function testNonSignificantRequestForUnknownBookingIsProcessed(): void {
		$this->calDAVService->method('getBookingByUid')->willReturn(null);
		$this->mailService->expects($this->once())->method('sendAccepted');

		$message = $this->buildRequest(false);
		$this->plugin()->handleScheduleRequest($message);

		$this->assertSame('ACCEPTED', $this->roomPartstat($message));
	}

	public function testNonSignificantRequestForDeclinedBookingIsProcessed(): void {
		$this->calDAVService->method('getBookingByUid')
			->willReturn(['uid' => 'test-booking-uid', 'partstat' => 'DECLINED']);
		$this->mailService->expects($this->once())->method('sendAccepted');

		$message = $this->buildRequest(false);
		$this->plugin()->handleScheduleRequest($message);

		$this->assertSame('ACCEPTED', $this->roomPartstat($message));
	}

	public function testSignificantRequestForExistingBookingIsProcessed(): void {
		$this->calDAVService->method('getBookingByUid')
			->willReturn(['uid' => 'test-booking-uid', 'partstat' => 'ACCEPTED']);
		$this->mailService->expects($this->once())->method('sendAccepted');

		$message = $this->buildRequest(true);
		$this->plugin()->handleScheduleRequest($message);

		$this->assertSame('1.2', $message->scheduleStatus);
	}

	public function testNonSignificantRequestReportsDeliveryFailure(): void {
		$this->calDAVService->method('getBookingByUid')
			->willReturn(['uid' => 'test-booking-uid', 'partstat' => 'ACCEPTED']);
		$this->deliverOk = false;
		$this->mailService->expects($this->never())->method('sendAccepted');

		$message = $this->buildRequest(false);
		$this->plugin()->handleScheduleRequest($message);

		$this->assertSame('5.0', $message->scheduleStatus);
	}
}
