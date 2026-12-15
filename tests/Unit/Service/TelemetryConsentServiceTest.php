<?php

declare(strict_types=1);

namespace OCA\RoomVox\Tests\Unit\Service;

use OCA\RoomVox\AuditLog\AuditLogger;
use OCA\RoomVox\Migration\QueueTelemetryConsent;
use OCA\RoomVox\Service\TelemetryConsentService;
use OCA\RoomVox\Tests\Unit\Support\InMemoryAppConfig;
use OCP\App\IAppManager;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IConfig;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\Migration\IOutput;
use OCP\Notification\IManager as INotificationManager;
use OCP\Notification\INotification;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The administrator's choice, and the repair step that asks for it
 * (design TELEMETRY.md 1.1.0, §2).
 */
class TelemetryConsentServiceTest extends TestCase {
    use InMemoryAppConfig;

    private INotificationManager $notifications;
    private IGroupManager $groupManager;
    private AuditLogger $auditLogger;
    /** @var string[] users notified, in order */
    private array $notified = [];
    private int $processed = 0;
    /** The clock the service reads. */
    private int $now = 0;
    /** The server's has_internet_connection setting. */
    private bool $online = true;

    protected function setUp(): void {
        $this->appValues = [];
        $this->notified = [];
        $this->processed = 0;
        $this->now = (new \DateTimeImmutable('2026-12-02 10:00:00 UTC'))->getTimestamp();
        $this->online = true;
        $this->auditLogger = $this->createMock(AuditLogger::class);

        $this->notifications = $this->createMock(INotificationManager::class);
        $this->notifications->method('createNotification')->willReturnCallback(function () {
            $user = '';
            $n = $this->createMock(INotification::class);
            $n->method('setUser')->willReturnCallback(function (string $uid) use (&$user, $n) {
                $user = $uid;
                return $n;
            });
            $n->method('getUser')->willReturnCallback(function () use (&$user) {
                return $user;
            });
            foreach (['setApp', 'setObject', 'setSubject', 'setDateTime'] as $setter) {
                $n->method($setter)->willReturnSelf();
            }
            return $n;
        });
        $this->notifications->method('notify')->willReturnCallback(function (INotification $n) {
            $this->notified[] = $n->getUser();
        });
        $this->notifications->method('markProcessed')->willReturnCallback(function () {
            $this->processed++;
        });

        $admins = [];
        foreach (['alice' => true, 'bob' => true, 'carol' => false] as $uid => $enabled) {
            $user = $this->createMock(IUser::class);
            $user->method('getUID')->willReturn($uid);
            $user->method('isEnabled')->willReturn($enabled);
            $admins[] = $user;
        }
        $group = $this->createMock(IGroup::class);
        $group->method('getUsers')->willReturn($admins);
        $this->groupManager = $this->createMock(IGroupManager::class);
        $this->groupManager->method('get')->willReturnCallback(fn (string $gid) => $gid === 'admin' ? $group : null);
    }

    private function consent(): TelemetryConsentService {
        $config = $this->createMock(IConfig::class);
        $config->method('getSystemValueBool')->willReturnCallback(
            fn (string $key, bool $default = false) => $key === 'has_internet_connection' ? $this->online : $default
        );
        $time = $this->createMock(ITimeFactory::class);
        $time->method('getTime')->willReturnCallback(fn () => $this->now);

        return new TelemetryConsentService(
            $this->createInMemoryAppConfig(),
            $this->notifications,
            $this->groupManager,
            $this->createMock(LoggerInterface::class),
            $config,
            $time,
            $this->auditLogger,
        );
    }

    private function advance(string $modifier): void {
        $this->now = (new \DateTimeImmutable('@' . $this->now))->modify($modifier)->getTimestamp();
    }

    private function runRepairStep(string $version = '1.6.0'): void {
        $appManager = $this->createMock(IAppManager::class);
        $appManager->method('getAppVersion')->willReturn($version);
        (new QueueTelemetryConsent($this->consent(), $appManager))->run($this->createMock(IOutput::class));
    }

    // ── Reading the choice ────────────────────────────────────────

    public function testMissingRowReadsAsOff(): void {
        $this->assertFalse($this->consent()->isEnabled());
    }

    public function testARecordedYesReadsAsOn(): void {
        $this->appValues['telemetry_enabled'] = 'true';
        $this->appValues['telemetry_consent_schema'] = '1';
        $this->assertTrue($this->consent()->isEnabled());
        $this->assertSame(1, $this->consent()->getConsentedSchema());
    }

    /**
     * Up to 1.5.0 every save of the general settings wrote 'true' back, so a
     * 'true' without a recorded field list is not a choice.
     */
    public function testATrueWithoutARecordedFieldListReadsAsOff(): void {
        $this->appValues['telemetry_enabled'] = 'true';
        $this->assertFalse($this->consent()->isEnabled());
        $this->assertSame(0, $this->consent()->getConsentedSchema());
        $this->assertTrue($this->consent()->needsAsking());
    }

    // ── The repair step ───────────────────────────────────────────

    public function testRepairSwitchesOffAnInstallationThatNeverChose(): void {
        $this->runRepairStep();
        $this->assertSame('false', $this->appValues['telemetry_enabled']);
    }

    public function testRepairKeepsARecordedYes(): void {
        $this->appValues['telemetry_enabled'] = 'true';
        $this->appValues['telemetry_consent_schema'] = '1';
        $this->runRepairStep();

        $this->assertSame('true', $this->appValues['telemetry_enabled']);
        $this->assertSame([], $this->notified, 'an administrator who said yes is not asked again');
    }

    public function testRepairSwitchesOffAYesWithoutARecordedFieldListAndAsks(): void {
        $this->appValues['telemetry_enabled'] = 'true';
        $this->runRepairStep('1.6.0');

        $this->assertSame('false', $this->appValues['telemetry_enabled']);
        $this->assertSame(['alice', 'bob'], $this->notified);
    }

    public function testRepairLeavesAnExplicitNo(): void {
        $this->appValues['telemetry_enabled'] = 'false';
        $this->assertFalse($this->consent()->switchOffUndecided(), 'nothing to write');
    }

    public function testAFreshInstallationAsksEveryEnabledAdministratorAndRecordsWhen(): void {
        $this->runRepairStep('1.6.2');
        $this->assertSame(['alice', 'bob'], $this->notified);
        $this->assertSame('1.6.2', $this->appValues['telemetry_asked_version']);
        $this->assertSame((string)$this->now, $this->appValues['telemetry_asked_at']);

        $this->runRepairStep('1.6.2');
        $this->assertSame(['alice', 'bob'], $this->notified, 'asked twice for one version');
    }

    /**
     * Up to 1.6.1 the question came once per app version and its time was not
     * recorded. Upgrading such an installation records the time instead of
     * asking, so 1.6.2 does not ask again and the next question waits.
     */
    public function testAnInstallationAskedUnderTheOldRuleIsNotAskedAgainAtUpgrade(): void {
        $this->appValues['telemetry_enabled'] = 'false';
        $this->appValues['telemetry_asked_version'] = '1.6.1';

        $this->runRepairStep('1.6.2');

        $this->assertSame([], $this->notified);
        $this->assertSame((string)$this->now, $this->appValues['telemetry_asked_at']);
        $this->assertSame('1.6.1', $this->appValues['telemetry_asked_version']);
    }

    public function testAPatchReleaseNeverAsksAgain(): void {
        $this->runRepairStep('1.6.0');
        $this->advance('+1 year');
        $this->runRepairStep('1.6.3');

        $this->assertSame(['alice', 'bob'], $this->notified, 'asked again within one minor version');
    }

    public function testANewMinorVersionWaitsSixMonths(): void {
        $this->runRepairStep('1.6.0');

        $this->advance('+5 months');
        $this->runRepairStep('1.7.0');
        $this->assertSame(['alice', 'bob'], $this->notified, 'asked again within six months');

        $this->advance('+1 month');
        $this->runRepairStep('1.7.1');
        $this->assertSame(['alice', 'bob', 'alice', 'bob'], $this->notified);
        $this->assertSame('1.7.1', $this->appValues['telemetry_asked_version']);
        $this->assertSame((string)$this->now, $this->appValues['telemetry_asked_at']);
    }

    public function testNoQuestionWithoutInternetAccess(): void {
        $this->online = false;
        $this->runRepairStep('1.6.2');

        $this->assertSame([], $this->notified);
        $this->assertArrayNotHasKey('telemetry_asked_version', $this->appValues);
        $this->assertArrayNotHasKey('telemetry_asked_at', $this->appValues);
    }

    public function testRepairNeverAsksAfterNeverAskAgain(): void {
        $this->appValues['telemetry_never_ask'] = 'true';
        $this->runRepairStep('1.6.0');
        $this->advance('+1 year');
        $this->runRepairStep('1.7.0');

        $this->assertSame([], $this->notified);
        $this->assertSame('false', $this->appValues['telemetry_enabled']);
    }

    // ── The three answers ─────────────────────────────────────────

    public function testShareSwitchesOnForTheCurrentSchemaAndDismisses(): void {
        $this->consent()->give();

        $this->assertSame('true', $this->appValues['telemetry_enabled']);
        $this->assertSame('1', $this->appValues['telemetry_consent_schema']);
        $this->assertSame(1, $this->processed);
        $this->assertFalse($this->consent()->needsAsking());
    }

    public function testNotNowOnlyDismisses(): void {
        $this->appValues['telemetry_enabled'] = 'false';
        $before = $this->appValues;

        $this->consent()->postpone();

        $this->assertSame($before, $this->appValues);
        $this->assertSame(1, $this->processed);
        $this->assertTrue($this->consent()->needsAsking());
    }

    public function testNeverAskAgainIsRememberedAndDismisses(): void {
        $this->consent()->neverAsk();

        $this->assertSame('true', $this->appValues['telemetry_never_ask']);
        $this->assertArrayNotHasKey('telemetry_enabled', $this->appValues);
        $this->assertSame(1, $this->processed);
        $this->assertFalse($this->consent()->needsAsking());
    }

    public function testWithdrawSwitchesOff(): void {
        $this->appValues['telemetry_enabled'] = 'true';
        $this->consent()->withdraw();
        $this->assertSame('false', $this->appValues['telemetry_enabled']);
    }

    public function testShareLogsEnabled(): void {
        $this->auditLogger->expects($this->once())
            ->method('log')
            ->with('roomvox.telemetry.enabled', 'Usage statistics were switched on for schema %s', ['schema' => 1]);
        $this->consent()->give();
    }

    public function testWithdrawLogsDisabled(): void {
        $this->auditLogger->expects($this->once())
            ->method('log')
            ->with('roomvox.telemetry.disabled', 'Usage statistics were switched off');
        $this->consent()->withdraw();
    }

    public function testRepairDoesNotLog(): void {
        $this->auditLogger->expects($this->never())->method('log');
        $this->consent()->switchOffUndecided();
    }
}
