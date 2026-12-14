<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\Infrastructure\Monitoring\Sentry;

use App\Shared\Application\Monitoring\Message\SchedulerHeartbeatMessage;
use App\Shared\Infrastructure\Monitoring\Sentry\SchedulerHeartbeatMessageHandler;
use App\Shared\Infrastructure\Monitoring\Sentry\SentryMonitoringSettings;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Sentry\CheckInStatus;
use Sentry\MonitorConfig;
use Sentry\State\HubInterface;

final class SchedulerHeartbeatMessageHandlerTest extends TestCase
{
    public function testChecksInWithTheConfigOfTheMonitor(): void
    {
        $hub = $this->createMock(HubInterface::class);
        $hub->expects(self::once())->method('captureCheckIn')->with(
            'scheduler-heartbeat',
            CheckInStatus::ok(),
            null,
            self::callback(static fn (MonitorConfig $config): bool => '*/15 * * * *' === $config->getSchedule()->getValue()
                && 10 === $config->getCheckinMargin()
                && 5 === $config->getMaxRuntime()
                && 'UTC' === $config->getTimezone()
                && 2 === $config->getFailureRecoveryThreshold()),
        );

        new SchedulerHeartbeatMessageHandler($hub, new SentryMonitoringSettings('https://key@o1.ingest.de.sentry.io/2'), new NullLogger())(new SchedulerHeartbeatMessage());
    }

    public function testSendsNothingWithoutSentry(): void
    {
        $hub = $this->createMock(HubInterface::class);
        $hub->expects(self::never())->method('captureCheckIn');

        new SchedulerHeartbeatMessageHandler($hub, new SentryMonitoringSettings(null), new NullLogger())(new SchedulerHeartbeatMessage());
    }

    public function testAFailingCheckInNeverFailsTheScheduler(): void
    {
        $hub = $this->createStub(HubInterface::class);
        $hub->method('captureCheckIn')->willThrowException(new \RuntimeException('transport down'));
        $logs = new TestHandler();

        new SchedulerHeartbeatMessageHandler($hub, new SentryMonitoringSettings('https://key@o1.ingest.de.sentry.io/2'), new Logger('test', [$logs]))(new SchedulerHeartbeatMessage());

        self::assertTrue($logs->hasWarningThatContains('sentry.heartbeat.failed'));
    }
}
