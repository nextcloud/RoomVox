<?php

declare(strict_types=1);

namespace OCA\RoomVox\Tests\Unit\Migration;

use OCA\RoomVox\Migration\MarkBookingsBusy;
use OCA\RoomVox\Service\CalDAVService;
use OCA\RoomVox\Service\RoomService;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;

class MarkBookingsBusyTest extends TestCase {
    /**
     * Every room is checked; a room with bookings that could not be updated
     * and a room that fails outright are reported, and the others still done.
     */
    public function testChecksEveryRoomAndReportsTrouble(): void {
        $roomService = $this->createMock(RoomService::class);
        $roomService->method('getAllRooms')->willReturn([
            ['id' => 'carpark', 'userId' => 'rb_carpark'],
            ['id' => 'broken', 'userId' => 'rb_broken'],
            ['id' => 'partly', 'userId' => 'rb_partly'],
            ['id' => 'aula', 'userId' => 'rb_aula'],
        ]);

        $checked = [];
        $calDAVService = $this->createMock(CalDAVService::class);
        $calDAVService->method('markBookingsBusy')->willReturnCallback(function (string $user) use (&$checked) {
            $checked[] = $user;
            return match ($user) {
                'rb_carpark' => ['fixed' => 3, 'failed' => 0],
                'rb_broken' => throw new \RuntimeException('database gone away'),
                'rb_partly' => ['fixed' => 1, 'failed' => 2],
                default => ['fixed' => 0, 'failed' => 0],
            };
        });

        $warnings = [];
        $output = $this->createMock(IOutput::class);
        $output->method('warning')->willReturnCallback(function (string $message) use (&$warnings) {
            $warnings[] = $message;
        });
        $output->expects($this->once())->method('info')
            ->with('Marked 4 bookings as busy in room calendars (2 failed)');

        (new MarkBookingsBusy($roomService, $calDAVService))->run($output);

        $this->assertSame(['rb_carpark', 'rb_broken', 'rb_partly', 'rb_aula'], $checked);
        $this->assertCount(2, $warnings);
        $this->assertStringContainsString('Room broken', $warnings[0]);
        $this->assertStringContainsString('Room partly: 2 bookings', $warnings[1]);
    }

    /** Nothing to do, nothing said: the step runs on every upgrade. */
    public function testSaysNothingWhenThereIsNothingToDo(): void {
        $roomService = $this->createMock(RoomService::class);
        $roomService->method('getAllRooms')->willReturn([['id' => 'aula', 'userId' => 'rb_aula']]);
        $calDAVService = $this->createMock(CalDAVService::class);
        $calDAVService->method('markBookingsBusy')->willReturn(['fixed' => 0, 'failed' => 0]);
        $output = $this->createMock(IOutput::class);
        $output->expects($this->never())->method('info');
        $output->expects($this->never())->method('warning');

        (new MarkBookingsBusy($roomService, $calDAVService))->run($output);
    }
}
