<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\GenericAnalysis\Infrastructure\Query;

use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\Statistics\GenericAnalysis\Domain\DTO\AnalysisQuery;
use App\Statistics\GenericAnalysis\Infrastructure\Query\AllocationPopulationSqlBuilder;
use App\Statistics\GenericAnalysis\Infrastructure\Query\GenericAllocationDistributionSqlBuilder;
use App\Statistics\GenericAnalysis\Infrastructure\Query\GenericAnalysisScopeSqlFilter;
use App\Statistics\GenericAnalysis\Registry\DimensionRegistry;
use App\Statistics\GenericAnalysis\Registry\MeasureRegistry;
use Doctrine\DBAL\ArrayParameterType;
use PHPUnit\Framework\TestCase;

final class GenericAllocationDistributionSqlBuilderTest extends TestCase
{
    private GenericAllocationDistributionSqlBuilder $builder;

    protected function setUp(): void
    {
        $this->builder = new GenericAllocationDistributionSqlBuilder(
            new AllocationPopulationSqlBuilder(new DimensionRegistry(), new GenericAnalysisScopeSqlFilter(), new MeasureRegistry()),
        );
    }

    public function testBuildsTransportTimeDistributionByUrgency(): void
    {
        [$sql, $params] = $this->builder->build(new AnalysisQuery(
            primaryDimensionKey: 'urgency',
            scopeCriteria: StatisticsScopeCriteria::public(),
            periodBounds: new StatisticsPeriodBounds(null),
        ));

        self::assertStringContainsString('urgency_code AS bucket', $sql);
        self::assertStringContainsString('CASE WHEN a.arrival_at >= a.created_at THEN EXTRACT(EPOCH FROM (a.arrival_at - a.created_at)) / 60.0 END AS value', $sql);
        self::assertStringContainsString('FROM allocation_stats_projection', $sql);
        // #1787: negative durations are left out of the distribution.
        self::assertStringContainsString('a.arrival_at >= a.created_at', $sql);
        self::assertSame([], $params);
    }

    public function testLeavesOutTheExcludedHospitals(): void
    {
        // #2862: the same population as the analysis builder in a reference comparison.
        [$sql, $params, $types] = $this->builder->build(new AnalysisQuery(
            primaryDimensionKey: 'urgency',
            scopeCriteria: StatisticsScopeCriteria::public(),
            periodBounds: new StatisticsPeriodBounds(null),
            excludedHospitalIds: [4, 5],
        ));

        self::assertStringContainsString('hospital_id NOT IN (:excluded_hospital_ids)', $sql);
        self::assertSame([4, 5], $params['excluded_hospital_ids']);
        self::assertSame(ArrayParameterType::INTEGER, $types['excluded_hospital_ids']);
    }

    public function testAppliesPeriodFilter(): void
    {
        $from = new \DateTimeImmutable('2024-01-01 00:00:00');
        $to = new \DateTimeImmutable('2025-01-01 00:00:00');

        [$sql, $params] = $this->builder->build(new AnalysisQuery(
            primaryDimensionKey: 'urgency',
            scopeCriteria: StatisticsScopeCriteria::public(),
            periodBounds: new StatisticsPeriodBounds($from, $to),
        ));

        self::assertStringContainsString('created_at >= :period_from', $sql);
        self::assertArrayHasKey('period_from', $params);
    }

    public function testBuildsTransportTimeDistributionWithSeriesDimension(): void
    {
        [$sql] = $this->builder->build(new AnalysisQuery(
            primaryDimensionKey: 'urgency',
            scopeCriteria: StatisticsScopeCriteria::public(),
            periodBounds: new StatisticsPeriodBounds(null),
            seriesDimensionKey: 'gender',
        ));

        self::assertStringContainsString('urgency_code AS bucket', $sql);
        self::assertStringContainsString('gender_code AS series', $sql);
        self::assertStringContainsString('ORDER BY bucket, series', $sql);
    }

    public function testAggregateAgeGroupFilterUsesRawAgeCondition(): void
    {
        [$sql] = $this->builder->build(new AnalysisQuery(
            primaryDimensionKey: 'urgency',
            scopeCriteria: StatisticsScopeCriteria::public(),
            periodBounds: new StatisticsPeriodBounds(null),
            filters: [
                new \App\Statistics\GenericAnalysis\Domain\DTO\AnalysisFilter(
                    dimensionKey: 'age_group',
                    operator: \App\Statistics\GenericAnalysis\Domain\Enum\AnalysisFilterOperator::Equals,
                    value: 'under_18',
                ),
            ],
        ));

        self::assertStringContainsString('a.age IS NOT NULL AND a.age < 18', $sql);
        self::assertStringNotContainsString('filter_age_group', $sql);
    }

    public function testInFilterUsesParameterizedDimensionExpression(): void
    {
        [$sql, $params, $types] = $this->builder->build(new AnalysisQuery(
            primaryDimensionKey: 'urgency',
            scopeCriteria: StatisticsScopeCriteria::public(),
            periodBounds: new StatisticsPeriodBounds(null),
            filters: [
                new \App\Statistics\GenericAnalysis\Domain\DTO\AnalysisFilter(
                    dimensionKey: 'department',
                    operator: \App\Statistics\GenericAnalysis\Domain\Enum\AnalysisFilterOperator::In,
                    value: [10, 20],
                ),
            ],
        ));

        self::assertStringContainsString('department_id IN (:filter_department)', $sql);
        self::assertSame([10, 20], $params['filter_department']);
        self::assertArrayHasKey('filter_department', $types);
    }

    public function testUnknownAgeGroupFilterSetsNoRestriction(): void
    {
        [$sql, $params] = $this->builder->build(new AnalysisQuery(
            primaryDimensionKey: 'urgency',
            scopeCriteria: StatisticsScopeCriteria::public(),
            periodBounds: new StatisticsPeriodBounds(null),
            filters: [
                new \App\Statistics\GenericAnalysis\Domain\DTO\AnalysisFilter(
                    dimensionKey: 'age_group',
                    operator: \App\Statistics\GenericAnalysis\Domain\Enum\AnalysisFilterOperator::Equals,
                    value: '0_18',
                ),
            ],
        ));

        self::assertStringNotContainsString('filter_age_group', $sql);
        self::assertStringNotContainsString('age >=', $sql);
        self::assertNotContains('0_18', $params);
    }

    public function testClinicalIndicatorAxesYieldOneValuePerIndicator(): void
    {
        // #2913: the unpivot of the count, and only rows whose allocation has the indicator of the bucket.
        [$sql] = $this->builder->build(new AnalysisQuery(
            primaryDimensionKey: 'clinical_resources',
            scopeCriteria: StatisticsScopeCriteria::public(),
            periodBounds: new StatisticsPeriodBounds(null),
        ));

        self::assertStringContainsString("FROM allocation_stats_projection a\nCROSS JOIN (VALUES ('resus'), ('cathlab')) AS i(indicator_key)", $sql);
        self::assertStringContainsString('i.indicator_key AS bucket', $sql);
        self::assertStringContainsString('AND (CASE i.indicator_key', $sql);
        self::assertStringContainsString('a.requires_resus IS TRUE', $sql);
    }
}
