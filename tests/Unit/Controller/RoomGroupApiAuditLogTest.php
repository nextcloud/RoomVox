<?php

declare(strict_types=1);

namespace OCA\RoomVox\Tests\Unit\Controller;

use OCA\RoomVox\AuditLog\AuditLogger;
use OCA\RoomVox\Controller\RoomGroupApiController;
use OCA\RoomVox\Service\PermissionService;
use OCA\RoomVox\Service\RoomGroupService;
use OCA\RoomVox\Service\RoomService;
use OCA\RoomVox\Tests\Unit\Support\EnglishL10N;
use OCP\Calendar\Room\IManager as IRoomManager;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class RoomGroupApiAuditLogTest extends TestCase {
    private function controller(AuditLogger $auditLogger, bool $isAdmin): RoomGroupApiController {
        $user = $this->createMock(IUser::class);
        $user->method('getUID')->willReturn('admin');
        $userSession = $this->createMock(IUserSession::class);
        $userSession->method('getUser')->willReturn($user);
        $groupManager = $this->createMock(IGroupManager::class);
        $groupManager->method('isAdmin')->willReturn($isAdmin);

        return new RoomGroupApiController(
            'roomvox',
            $this->createMock(IRequest::class),
            $this->createMock(RoomGroupService::class),
            $this->createMock(RoomService::class),
            $this->createMock(PermissionService::class),
            $this->createMock(IRoomManager::class),
            $userSession,
            $groupManager,
            $this->createMock(LoggerInterface::class),
            new EnglishL10N(),
            $auditLogger,
        );
    }

    public function testSetPermissionsLogsUpdate(): void {
        $auditLogger = $this->createMock(AuditLogger::class);
        $auditLogger->expects($this->once())
            ->method('log')
            ->with('roomvox.room_group_permissions.updated', 'Permissions of room group %s were updated', ['groupId' => 'group1']);

        $this->assertSame(200, $this->controller($auditLogger, true)->setPermissions('group1')->getStatus());
    }

    public function testForbiddenSetPermissionsDoesNotLog(): void {
        $auditLogger = $this->createMock(AuditLogger::class);
        $auditLogger->expects($this->never())->method('log');

        $this->assertSame(403, $this->controller($auditLogger, false)->setPermissions('group1')->getStatus());
    }
}
