<?php

declare(strict_types=1);

namespace OCA\RoomVox\Tests\Unit\Service;

use OCA\RoomVox\AuditLog\AuditLogger;
use OCA\RoomVox\Service\ApiTokenService;
use OCP\IAppConfig;
use OCP\Security\ISecureRandom;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class ApiTokenServiceTest extends TestCase {
    private ApiTokenService $service;
    private IAppConfig $appConfig;
    private ISecureRandom $secureRandom;
    private AuditLogger $auditLogger;

    protected function setUp(): void {
        $this->appConfig = $this->createMock(IAppConfig::class);
        $this->secureRandom = $this->createMock(ISecureRandom::class);
        $logger = $this->createMock(LoggerInterface::class);
        $this->auditLogger = $this->createMock(AuditLogger::class);

        $this->service = new ApiTokenService($this->appConfig, $this->secureRandom, $logger, $this->auditLogger);
    }

    public function testHasScopeReadCanRead(): void {
        $token = ['scope' => 'read'];
        $this->assertTrue($this->service->hasScope($token, 'read'));
    }

    public function testHasScopeReadCannotBook(): void {
        $token = ['scope' => 'read'];
        $this->assertFalse($this->service->hasScope($token, 'book'));
        $this->assertFalse($this->service->hasScope($token, 'admin'));
    }

    public function testHasScopeBookCanReadAndBook(): void {
        $token = ['scope' => 'book'];
        $this->assertTrue($this->service->hasScope($token, 'read'));
        $this->assertTrue($this->service->hasScope($token, 'book'));
        $this->assertFalse($this->service->hasScope($token, 'admin'));
    }

    public function testHasScopeAdminCanDoAll(): void {
        $token = ['scope' => 'admin'];
        $this->assertTrue($this->service->hasScope($token, 'read'));
        $this->assertTrue($this->service->hasScope($token, 'book'));
        $this->assertTrue($this->service->hasScope($token, 'admin'));
    }

    public function testHasScopeUnknownScope(): void {
        $token = ['scope' => 'unknown'];
        $this->assertFalse($this->service->hasScope($token, 'read'));
    }

    public function testHasRoomAccessAllRooms(): void {
        $token = ['roomIds' => []];
        $this->assertTrue($this->service->hasRoomAccess($token, 'any-room'));
    }

    public function testHasRoomAccessSpecificRoomAllowed(): void {
        $token = ['roomIds' => ['room-a', 'room-b']];
        $this->assertTrue($this->service->hasRoomAccess($token, 'room-a'));
        $this->assertTrue($this->service->hasRoomAccess($token, 'room-b'));
    }

    public function testHasRoomAccessSpecificRoomDenied(): void {
        $token = ['roomIds' => ['room-a']];
        $this->assertFalse($this->service->hasRoomAccess($token, 'room-c'));
    }

    public function testCreateTokenLogsWithoutSecret(): void {
        $this->secureRandom->method('generate')->willReturnOnConsecutiveCalls('abc123def456', str_repeat('x', 40));
        $this->appConfig->method('getValueString')->willReturn('[]');

        $this->auditLogger->expects($this->once())
            ->method('log')
            ->with('roomvox.api_token.created', 'API token %s (%s) was created with scope %s', [
                'tokenId' => 'tok_abc123def456',
                'tokenName' => 'Display',
                'scope' => 'read',
            ]);

        $this->service->createToken('Display', 'read');
    }

    public function testDeleteTokenLogsDeletion(): void {
        $this->appConfig->method('getValueString')->willReturnCallback(
            fn (string $app, string $key, string $default = '') => match ($key) {
                'api_token/tok_1' => json_encode(['id' => 'tok_1', 'tokenHash' => 'h']),
                'api_tokens_index' => json_encode(['tok_1']),
                default => $default,
            }
        );

        $this->auditLogger->expects($this->once())
            ->method('log')
            ->with('roomvox.api_token.deleted', 'API token %s was deleted', ['tokenId' => 'tok_1']);

        $this->assertTrue($this->service->deleteToken('tok_1'));
    }

    public function testDeleteMissingTokenDoesNotLog(): void {
        $this->appConfig->method('getValueString')->willReturnCallback(
            fn (string $app, string $key, string $default = '') => $default
        );

        $this->auditLogger->expects($this->never())->method('log');

        $this->assertFalse($this->service->deleteToken('tok_missing'));
    }
}
