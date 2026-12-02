<?php

declare(strict_types=1);

namespace OCA\RoomVox\Migration;

use OCA\RoomVox\Service\CalDAVService;
use OCA\RoomVox\Service\RoomService;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

/**
 * Make bookings marked "Show time as Free" take their room again.
 *
 * Until issue #53 was fixed, a booking kept the organizer's TRANSP:TRANSPARENT
 * in the room calendar, so free/busy showed the room as free while RoomVox
 * refused the next booking for that time. New bookings are stored as busy
 * now; this step corrects the ones already there that have not ended. It
 * changes nothing else in a booking, sends no emails, and is safe to run
 * more than once.
 */
class MarkBookingsBusy implements IRepairStep {
    public function __construct(
        private RoomService $roomService,
        private CalDAVService $calDAVService,
    ) {
    }

    public function getName(): string {
        return 'Make RoomVox bookings marked as free take their room';
    }

    public function run(IOutput $output): void {
        $fixed = 0;
        $failed = 0;
        foreach ($this->roomService->getAllRooms() as $room) {
            // One room's trouble must not leave the others as they are.
            try {
                $result = $this->calDAVService->markBookingsBusy($room['userId']);
                $fixed += $result['fixed'];
                if ($result['failed'] > 0) {
                    $failed += $result['failed'];
                    $output->warning("Room {$room['id']}: {$result['failed']} bookings could not be updated and still show the room as free");
                }
            } catch (\Throwable $e) {
                $output->warning("Room {$room['id']}: bookings not checked: " . $e->getMessage());
            }
        }

        if ($fixed > 0 || $failed > 0) {
            $output->info("Marked {$fixed} bookings as busy in room calendars ({$failed} failed)");
        }
    }
}
