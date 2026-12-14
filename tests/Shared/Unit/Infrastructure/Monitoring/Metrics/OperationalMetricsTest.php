<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\Infrastructure\Monitoring\Metrics;

use App\Notification\Domain\Enum\NotificationDeliveryFailureReason;
use App\Shared\Infrastructure\Monitoring\Metrics\MetricCatalog;
use App\Shared\Infrastructure\Monitoring\Metrics\OperationalMetrics;
use App\Shared\Infrastructure\Monitoring\Sentry\SentryMonitoringSettings;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Sentry\Unit;

final class OperationalMetricsTest extends TestCase
{
    /** @var list<array{string, string, int|float, array<string, string>, ?Unit}> */
    private array $sent = [];

    public function testSendsACatalogedCounterWithBoundedAttributes(): void
    {
        $this->metrics()->count(MetricCatalog::IMPORT_ROWS, ['kind' => 'allocation', 'result' => 'rejected'], 12);

        self::assertSame([['counter', 'import.rows', 12, ['kind' => 'allocation', 'result' => 'rejected'], null]], $this->sent);
    }

    public function testValuesOutsideTheListBecomeOtherAndUnknownAttributesAreDropped(): void
    {
        $this->metrics()->count(MetricCatalog::IMPORT_ROWS, [
            'kind' => 'allocation',
            'result' => 'user@example.test',
            'hospital_id' => '17',
            'username' => 'jdoe',
        ]);

        self::assertSame(['kind' => 'allocation', 'result' => 'other'], $this->sent[0][3]);
    }

    public function testCodeIdentifiersAcceptNamesButNoIdsOrText(): void
    {
        $metrics = $this->metrics();

        $metrics->count(MetricCatalog::JOB_RUNS, ['job' => 'closure_rebuild', 'status' => 'failed']);
        $metrics->count(MetricCatalog::JOB_RUNS, ['job' => 'user_17', 'status' => 'failed']);
        $metrics->count(MetricCatalog::SECURITY_RATE_LIMITED, ['limiter' => 'jdoe@example.test']);
        $metrics->count(MetricCatalog::SECURITY_RATE_LIMITED, ['limiter' => 'Register Form']);

        self::assertSame(
            [['job' => 'closure_rebuild', 'status' => 'failed'], ['job' => 'other', 'status' => 'failed'], ['limiter' => 'other'], ['limiter' => 'other']],
            array_column($this->sent, 3),
        );
    }

    public function testSendsDistributionsInMilliseconds(): void
    {
        $this->metrics()->distribution(MetricCatalog::JOB_RUN_DURATION, 1234.5, ['job' => 'closure_import', 'status' => 'failed']);

        self::assertSame('distribution', $this->sent[0][0]);
        self::assertSame(1234.5, $this->sent[0][2]);
        self::assertEquals(Unit::millisecond(), $this->sent[0][4]);
    }

    public function testSendsNothingWithoutSentry(): void
    {
        $this->metrics(dsn: null)->count(MetricCatalog::JOB_RUNS, ['job' => 'closure_rebuild', 'status' => 'succeeded']);

        self::assertSame([], $this->sent);
    }

    public function testSkipsUnknownMetricsAndMetricsOfTheWrongKind(): void
    {
        $metrics = $this->metrics();

        $metrics->count('user.logged_in.jdoe');
        $metrics->count(MetricCatalog::JOB_RUN_DURATION);

        self::assertSame([], $this->sent);
    }

    public function testAFailingSdkNeverReachesTheCaller(): void
    {
        $logs = new TestHandler();
        $metrics = new OperationalMetrics(
            new SentryMonitoringSettings('https://key@o1.ingest.de.sentry.io/2'),
            new Logger('test', [$logs]),
            static fn (): never => throw new \RuntimeException('transport down'),
        );

        $metrics->count(MetricCatalog::JOB_RUNS, ['job' => 'closure_rebuild', 'status' => 'succeeded']);

        self::assertTrue($logs->hasDebugThatContains('sentry.metric.failed'));
    }

    public function testEnumAndBooleanValuesAreSentAsStrings(): void
    {
        $this->metrics()->count(MetricCatalog::NOTIFICATION_DELIVERY_FAILED, ['reason' => NotificationDeliveryFailureReason::TransportFailed]);
        $this->metrics()->count(MetricCatalog::IMPORT_ROWS, ['kind' => true]);

        self::assertSame([['reason' => 'transport_failed'], ['kind' => 'other']], array_column($this->sent, 3));
    }

    public function testSendsSecondsWhereTheCatalogSaysSo(): void
    {
        $this->metrics()->distribution(MetricCatalog::MESSENGER_QUEUE_OLDEST_PENDING_AGE, 90);

        self::assertEquals(Unit::second(), $this->sent[0][4]);
    }

    public function testHandsCountersAndDistributionsToTheSdk(): void
    {
        $logs = new TestHandler();
        $metrics = new OperationalMetrics(new SentryMonitoringSettings('https://key@o1.ingest.de.sentry.io/2'), new Logger('test', [$logs]));

        $metrics->count(MetricCatalog::MAIL_SENT);
        $metrics->distribution(MetricCatalog::MESSENGER_QUEUE_PENDING, 3);

        self::assertFalse($logs->hasDebugThatContains('sentry.metric.failed'), 'the SDK takes both without a client');
    }

    private function metrics(?string $dsn = 'https://key@o1.ingest.de.sentry.io/2'): OperationalMetrics
    {
        return new OperationalMetrics(
            new SentryMonitoringSettings($dsn),
            new NullLogger(),
            function (string $type, string $name, int|float $value, array $attributes, ?Unit $unit): void {
                $this->sent[] = [$type, $name, $value, $attributes, $unit];
            },
        );
    }
}
