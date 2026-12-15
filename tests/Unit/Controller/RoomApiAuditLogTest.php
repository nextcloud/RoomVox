<?php

declare(strict_types=1);

namespace OCA\RoomVox\Tests\Unit\Controller;

use OCA\RoomVox\AuditLog\AuditLogger;
use OCA\RoomVox\Controller\RoomApiController;
use OCA\RoomVox\Service\CalDAVService;
use OCA\RoomVox\Service\ImportExportService;
use OCA\RoomVox\Service\MailService;
use OCA\RoomVox\Service\PermissionService;
use OCA\RoomVox\Service\RoomService;
use OCA\RoomVox\Tests\Unit\Support\EnglishL10N;
use OCP\BackgroundJob\IJobList;
use OCP\Calendar\Room\IManager as IRoomManager;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class RoomApiAuditLogTest extends TestCase {
    private RoomService $roomService;
    private AuditLogger $auditLogger;
    private bool $isAdmin = true;

    private function controller(): RoomApiController {
        $user = $this->createMock(IUser::class);
        $user->method('getUID')->willReturn('admin');
        $userSession = $this->createMock(IUserSession::class);
        $userSession->method('getUser')->willReturn($user);
        $groupManager = $this->createMock(IGroupManager::class);
        $groupManager->method('isAdmin')->willReturn($this->isAdmin);

        return new RoomApiController(
            'roomvox',
            $this->createMock(IRequest::class),
            $this->roomService,
            $this->createMock(PermissionService::class),
            $this->createMock(CalDAVService::class),
            $this->createMock(MailService::class),
            $this->createMock(ImportExportService::class),
            $this->createMock(IRoomManager::class),
            $userSession,
            $this->createMock(IUserManager::class),
            $groupManager,
            $this->createMock(IJobList::class),
            $this->createMock(IURLGenerator::class),
            $this->createMock(LoggerInterface::class),
            new EnglishL10N(),
            $this->auditLogger,
        );
    }

    protected function setUp(): void {
        $this->roomService = $this->createMock(RoomService::class);
        $this->auditLogger = $this->createMock(AuditLogger::class);
        $this->isAdmin = true;
    }

    public function testDestroyLogsRoomDeletion(): void {
        $this->roomService->method('getRoom')->willReturn(['id' => 'room1', 'userId' => 'rb_room1']);
        $this->auditLogger->expects($this->once())
            ->method('log')
            ->with('roomvox.room.deleted', 'Room %s was deleted', ['roomId' => 'room1']);

        $this->assertSame(200, $this->controller()->destroy('room1')->getStatus());
    }

    public function testDestroyOfMissingRoomDoesNotLog(): void {
        $this->roomService->method('getRoom')->willReturn(null);
        $this->auditLogger->expects($this->never())->method('log');

        $this->assertSame(404, $this->controller()->destroy('nope')->getStatus());
    }

    public function testSetPermissionsLogsUpdate(): void {
        $this->auditLogger->expects($this->once())
            ->method('log')
            ->with('roomvox.room_permissions.updated', 'Permissions of room %s were updated', ['roomId' => 'room1']);

        $this->assertSame(200, $this->controller()->setPermissions('room1')->getStatus());
    }

    public function testForbiddenSetPermissionsDoesNotLog(): void {
        $this->isAdmin = false;
        $this->auditLogger->expects($this->never())->method('log');

        $this->assertSame(403, $this->controller()->setPermissions('room1')->getStatus());
    }
}
