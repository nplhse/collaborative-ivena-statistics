<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\Infrastructure\Monitoring\Sentry;

use App\Shared\Application\Health\HealthCheckService;
use App\Shared\Application\Health\HealthCheckStatus;
use App\Shared\Application\Monitoring\Message\WatchHealthMessage;
use App\Shared\Infrastructure\Maintenance\MaintenanceMode;
use App\Shared\Infrastructure\Monitoring\Health\DatabaseHealthQuery;
use App\Shared\Infrastructure\Monitoring\Health\MaintenanceHealthCheck;
use App\Shared\Infrastructure\Monitoring\Sentry\HealthWatchMessageHandler;
use App\Shared\Infrastructure\Monitoring\Sentry\SentryMonitoringSettings;
use App\Tests\Support\Health\FakeHealthCheck;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Result;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Sentry\Event;
use Sentry\Severity;
use Sentry\State\HubInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class HealthWatchMessageHandlerTest extends TestCase
{
    private const string DSN = 'https://key@o1.ingest.de.sentry.io/2';

    private FakeHealthCheck $check;

    private ArrayAdapter $cache;

    /** @var list<Event> */
    private array $events = [];

    private TestHandler $logs;

    private string $flagFile;

    protected function setUp(): void
    {
        $this->check = new FakeHealthCheck();
        $this->cache = new ArrayAdapter();
        $this->logs = new TestHandler();
        $this->flagFile = sys_get_temp_dir().'/health-watch-'.bin2hex(random_bytes(4)).'/enabled';
    }

    protected function tearDown(): void
    {
        new MaintenanceMode($this->flagFile)->disable();
        @rmdir(\dirname($this->flagFile));
    }

    public function testACheckThatGetsWorseSendsOneEventGroupedByTheCheck(): void
    {
        $this->check->set(HealthCheckStatus::Degraded, 'overdue: kpi_daily (9 h)');

        $this->watch();
        $this->watch();

        self::assertCount(1, $this->events, 'the second run sees no change');
        $event = $this->events[0];
        self::assertSame('Health check scheduled_jobs is degraded', $event->getMessage());
        self::assertSame(['health-check', 'scheduled_jobs'], $event->getFingerprint());
        self::assertEquals(Severity::warning(), $event->getLevel());
        self::assertSame(['health.check' => 'scheduled_jobs', 'health.status' => 'degraded'], $event->getTags());
        self::assertSame(['value' => 'overdue: kpi_daily (9 h)'], $event->getExtra());
    }

    public function testDegradedToUnhealthyIsReportedAgainButNotTheWayBack(): void
    {
        $this->check->set(HealthCheckStatus::Degraded);
        $this->watch();
        $this->check->set(HealthCheckStatus::Unhealthy);
        $this->watch();
        $this->check->set(HealthCheckStatus::Degraded);
        $this->watch();

        self::assertSame(
            ['Health check scheduled_jobs is degraded', 'Health check scheduled_jobs is unhealthy'],
            array_map(static fn (Event $event): ?string => $event->getMessage(), $this->events),
        );
        self::assertFalse($this->logs->hasRecords(Level::Warning));
    }

    public function testAHealthyCheckAgainIsLoggedNotSent(): void
    {
        $this->check->set(HealthCheckStatus::Degraded);
        $this->watch();
        $this->check->set(HealthCheckStatus::Healthy);
        $this->watch();

        self::assertCount(1, $this->events);
        self::assertTrue($this->logs->hasRecord(['message' => 'health.recovered', 'context' => ['check' => 'scheduled_jobs']], Level::Warning));
    }

    public function testHealthyChecksSendNothing(): void
    {
        $this->watch();

        self::assertSame([], $this->events);
        self::assertFalse($this->logs->hasRecords(Level::Warning));
    }

    public function testTheMaintenanceCheckIsNeverReported(): void
    {
        $this->check->set(HealthCheckStatus::Degraded, 'on', MaintenanceHealthCheck::KEY);

        $this->watch();

        self::assertSame([], $this->events);
    }

    public function testNothingRunsDuringAMaintenance(): void
    {
        new MaintenanceMode($this->flagFile)->enable();
        $this->check->set(HealthCheckStatus::Degraded);

        $this->watch();

        self::assertSame([], $this->events);
        self::assertSame(0, $this->check->runs);
    }

    public function testNothingRunsWithoutSentry(): void
    {
        $this->check->set(HealthCheckStatus::Degraded);

        $this->watch(dsn: null);

        self::assertSame([], $this->events);
        self::assertSame(0, $this->check->runs);
    }

    public function testAFailingReportIsLoggedAndNeverFailsTheScheduler(): void
    {
        $this->check->set(HealthCheckStatus::Degraded);
        $hub = $this->createStub(HubInterface::class);
        $hub->method('captureEvent')->willThrowException(new \RuntimeException('transport down'));

        $this->watch(hub: $hub);

        self::assertTrue($this->logs->hasWarningThatContains('sentry.health_watch.failed'));
    }

    private function watch(?string $dsn = self::DSN, ?HubInterface $hub = null): void
    {
        if (!$hub instanceof HubInterface) {
            $hub = $this->createStub(HubInterface::class);
            $hub->method('captureEvent')->willReturnCallback(function (Event $event): null {
                $this->events[] = $event;

                return null;
            });
        }

        $result = $this->createStub(Result::class);
        $result->method('fetchOne')->willReturn(0);
        $connection = $this->createStub(Connection::class);
        $connection->method('executeQuery')->willReturn($result);
        $connection->method('fetchOne')->willReturn(0);

        new HealthWatchMessageHandler(
            new HealthCheckService(new DatabaseHealthQuery($connection), '0.5.0', [$this->check]),
            new MaintenanceMode($this->flagFile),
            $this->cache,
            $hub,
            new SentryMonitoringSettings($dsn),
            new Logger('test', [$this->logs]),
        )(new WatchHealthMessage());
    }
}
