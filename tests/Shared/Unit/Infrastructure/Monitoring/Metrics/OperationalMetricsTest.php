<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\Infrastructure\Monitoring\Metrics;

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
        $this->metrics()->count(MetricCatalog::IMPORT_RUNS, ['kind' => 'allocation', 'outcome' => 'succeeded']);

        self::assertSame([['counter', 'import.runs', 1, ['kind' => 'allocation', 'outcome' => 'succeeded'], null]], $this->sent);
    }

    public function testValuesOutsideTheListBecomeOtherAndUnknownAttributesAreDropped(): void
    {
        $this->metrics()->count(MetricCatalog::IMPORT_RUNS, [
            'kind' => 'allocation',
            'outcome' => 'user@example.test',
            'hospital_id' => '17',
            'username' => 'jdoe',
        ]);

        self::assertSame(['kind' => 'allocation', 'outcome' => 'other'], $this->sent[0][3]);
    }

    public function testSendsDistributionsInMilliseconds(): void
    {
        $this->metrics()->distribution(MetricCatalog::IMPORT_RUN_DURATION, 1234.5, ['kind' => 'closure', 'outcome' => 'failed']);

        self::assertSame('distribution', $this->sent[0][0]);
        self::assertSame(1234.5, $this->sent[0][2]);
        self::assertEquals(Unit::millisecond(), $this->sent[0][4]);
    }

    public function testSendsNothingWithoutSentry(): void
    {
        $this->metrics(dsn: null)->count(MetricCatalog::IMPORT_RUNS, ['kind' => 'allocation', 'outcome' => 'succeeded']);

        self::assertSame([], $this->sent);
    }

    public function testSkipsUnknownMetricsAndMetricsOfTheWrongKind(): void
    {
        $metrics = $this->metrics();

        $metrics->count('user.logged_in.jdoe');
        $metrics->count(MetricCatalog::IMPORT_RUN_DURATION);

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

        $metrics->count(MetricCatalog::IMPORT_RUNS, ['kind' => 'allocation', 'outcome' => 'succeeded']);

        self::assertTrue($logs->hasDebugThatContains('sentry.metric.failed'));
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
