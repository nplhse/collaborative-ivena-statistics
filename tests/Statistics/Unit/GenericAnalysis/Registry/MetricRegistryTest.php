<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\GenericAnalysis\Registry;

use App\Statistics\GenericAnalysis\Domain\Enum\MetricComputationKind;
use App\Statistics\GenericAnalysis\Domain\Enum\MetricFormat;
use App\Statistics\GenericAnalysis\Domain\Exception\UnknownAnalysisMetricException;
use App\Statistics\GenericAnalysis\Registry\MetricRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MetricRegistryTest extends TestCase
{
    private const array BOOLEAN_RATES = [
        'resus_rate' => 'requires_resus',
        'cpr_rate' => 'is_cpr',
        'shock_rate' => 'is_shock',
        'ventilation_rate' => 'is_ventilated',
        'cathlab_rate' => 'requires_cathlab',
        'pregnancy_rate' => 'is_pregnant',
        'work_accident_rate' => 'is_work_accident',
        'with_physician_rate' => 'is_with_physician',
    ];

    private MetricRegistry $registry;

    protected function setUp(): void
    {
        $this->registry = new MetricRegistry();
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function metricKeys(): iterable
    {
        yield 'count' => ['count', true];
        yield 'mean age is not offered' => ['mean_age', false];
        yield 'median age is not offered' => ['median_age', false];
        yield 'percent of total' => ['percent_of_total', true];
        yield 'percent of bucket' => ['percent_of_bucket', true];
        foreach (self::transportMetricKeys() as $key) {
            yield $key => [$key, true];
        }
        foreach (array_keys(self::BOOLEAN_RATES) as $key) {
            yield $key => [$key, true];
        }
        yield 'prevalence rate' => ['prevalence_rate', true];
        yield 'infection rate' => ['infection_rate', true];
    }

    #[DataProvider('metricKeys')]
    public function testHasOnlyTheRegisteredMetrics(string $key, bool $expected): void
    {
        $has = $this->registry->has($key);

        self::assertSame($expected, $has);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function transportMetrics(): iterable
    {
        foreach (self::transportMetricKeys() as $key) {
            yield $key => [$key];
        }
    }

    #[DataProvider('transportMetrics')]
    public function testRegistersTransportMetrics(string $key): void
    {
        $metric = $this->registry->get($key);

        self::assertSame(MetricComputationKind::SqlAggregate, $metric->computationKind);
        self::assertSame(MetricFormat::Minutes, $metric->defaultFormat);
        self::assertSame(1, $metric->defaultPrecision);
        self::assertSame('transport_time_minutes', $metric->sourceColumn);
        self::assertStringContainsString('AS '.$key, $metric->sqlSelectExpression ?? '');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function transportMetricExpressions(): iterable
    {
        yield 'mean uses the epoch difference' => ['mean_transport_time', 'AVG(CASE WHEN a.arrival_at >= a.created_at THEN EXTRACT(EPOCH FROM (a.arrival_at - a.created_at))'];
        yield 'median uses the 50th percentile' => ['median_transport_time', 'PERCENTILE_CONT(0.5)'];
        yield 'median uses the arrival difference' => ['median_transport_time', 'a.arrival_at - a.created_at'];
    }

    #[DataProvider('transportMetricExpressions')]
    public function testTransportMetricExpression(string $key, string $expectedPart): void
    {
        $expression = $this->registry->get($key)->sqlSelectExpression;

        self::assertStringContainsString($expectedPart, $expression ?? '');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function booleanRates(): iterable
    {
        foreach (self::BOOLEAN_RATES as $key => $column) {
            yield $key => [$key, $column];
        }
    }

    #[DataProvider('booleanRates')]
    public function testRegistersBooleanRateMetrics(string $key, string $column): void
    {
        $metric = $this->registry->get($key);

        self::assertSame(MetricFormat::Percent, $metric->defaultFormat);
        self::assertSame($column, $metric->sourceColumn);
        self::assertStringContainsString(sprintf('FILTER (WHERE a.%s IS TRUE)', $column), $metric->sqlSelectExpression ?? '');
        self::assertStringContainsString('NULLIF(COUNT(*), 0)', $metric->sqlSelectExpression ?? '');
    }

    public function testRegistersPrevalenceRateMetric(): void
    {
        $metric = $this->registry->get('prevalence_rate');

        self::assertSame(MetricFormat::Percent, $metric->defaultFormat);
        self::assertSame(MetricComputationKind::SqlAggregate, $metric->computationKind);
    }

    public function testRegistersInfectionRateMetric(): void
    {
        $metric = $this->registry->get('infection_rate');

        self::assertSame(MetricFormat::Percent, $metric->defaultFormat);
        self::assertSame('infection_id', $metric->sourceColumn);
        self::assertStringContainsString('infection_id IS NOT NULL', $metric->sqlSelectExpression ?? '');
    }

    public function testCountSqlAliasIsWhitelisted(): void
    {
        $count = $this->registry->get('count');

        self::assertSame(MetricComputationKind::SqlAggregate, $count->computationKind);
        self::assertStringContainsString('COUNT(*)::INT AS count', $count->sqlSelectExpression ?? '');
    }

    public function testUnknownMetricThrows(): void
    {
        $this->expectException(UnknownAnalysisMetricException::class);
        $this->registry->get('evil_metric');
    }

    /**
     * @return list<string>
     */
    private static function transportMetricKeys(): array
    {
        return ['mean_transport_time', 'median_transport_time', 'p25_transport_time', 'p75_transport_time', 'p90_transport_time'];
    }
}
