<?php

declare(strict_types=1);

namespace OCA\RoomVox\Tests\Unit\AuditLog;

use OCA\RoomVox\AuditLog\AuditLogger;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use PHPUnit\Framework\TestCase;

class AuditLoggerTest extends TestCase {
    public function testLogDispatchesCriticalActionEvent(): void {
        $dispatched = null;
        $dispatcher = $this->createMock(IEventDispatcher::class);
        $dispatcher->expects($this->once())
            ->method('dispatchTyped')
            ->willReturnCallback(function (CriticalActionPerformedEvent $event) use (&$dispatched): void {
                $dispatched = $event;
            });

        (new AuditLogger($dispatcher))->log('roomvox.room.deleted', 'Room %s was deleted', ['roomId' => 'room1']);

        $this->assertSame('Room %s was deleted', $dispatched->getLogMessage());
        $this->assertSame(['roomId' => 'room1'], $dispatched->getParameters());
        $this->assertFalse($dispatched->getObfuscateParameters());
        if (method_exists(CriticalActionPerformedEvent::class, 'getOperation')) {
            $this->assertSame('roomvox.room.deleted', $dispatched->getOperation());
        }
    }
}
