<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\GenericAnalysis\Infrastructure\Query;

use App\Statistics\Application\Cohort\HospitalCohortKey;
use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\Statistics\Application\FactSource\EncounterFactSourceRegistry;
use App\Statistics\Application\Mapping\AllocationStatsHospitalLocationProjectionCode;
use App\Statistics\Application\Mapping\AllocationStatsHospitalTierProjectionCode;
use App\Statistics\Contract\FactSource\EncounterFactSource;
use App\Statistics\Contract\FactSource\EncounterFactSourceProviderInterface;
use App\Statistics\Contract\FactSource\FactMeasure;
use App\Statistics\GenericAnalysis\Domain\DTO\AnalysisQuery;
use App\Statistics\GenericAnalysis\Domain\Exception\InvalidAnalysisConfigurationException;
use App\Statistics\GenericAnalysis\Domain\Exception\UnknownAnalysisDimensionException;
use App\Statistics\GenericAnalysis\Domain\ReferenceComparison;
use App\Statistics\GenericAnalysis\Infrastructure\Query\AllocationPopulationSqlBuilder;
use App\Statistics\GenericAnalysis\Infrastructure\Query\GenericAllocationAnalysisSqlBuilder;
use App\Statistics\GenericAnalysis\Infrastructure\Query\GenericAnalysisScopeSqlFilter;
use App\Statistics\GenericAnalysis\Registry\DimensionRegistry;
use App\Statistics\GenericAnalysis\Registry\MeasureRegistry;
use App\Statistics\GenericAnalysis\Registry\MetricRegistry;
use Doctrine\DBAL\ArrayParameterType;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\TranslatableMessage;

final class GenericAllocationAnalysisSqlBuilderTest extends TestCase
{
    private GenericAllocationAnalysisSqlBuilder $builder;

    protected function setUp(): void
    {
        $this->builder = new GenericAllocationAnalysisSqlBuilder(
            new AllocationPopulationSqlBuilder(new DimensionRegistry(), new GenericAnalysisScopeSqlFilter(), new MeasureRegistry()),
            new MetricRegistry(),
        );
    }

    public function testBuildsParameterizedCountByMonth(): void
    {
        $from = new \DateTimeImmutable('2024-01-01 00:00:00');
        $to = new \DateTimeImmutable('2025-01-01 00:00:00');

        [$sql, $params] = $this->builder->build(new AnalysisQuery(
            primaryDimensionKey: 'month',
            scopeCriteria: new StatisticsScopeCriteria([10, 20]),
            periodBounds: new StatisticsPeriodBounds($from, $to),
        ));

        self::assertStringContainsString('created_month AS bucket', $sql);
        self::assertStringContainsString('COUNT(*)::INT AS count', $sql);
        self::assertStringContainsString('FROM allocation_stats_projection', $sql);
        self::assertStringContainsString('hospital_id IN (:scope_hospital_ids)', $sql);
        self::assertStringContainsString('created_at >= :period_from', $sql);
        self::assertStringContainsString('created_at < :period_to_exclusive', $sql);
        self::assertStringNotContainsString(';', $sql);
        self::assertStringNotContainsString('age IS NOT NULL', $sql);
        self::assertSame([10, 20], $params['scope_hospital_ids']);
    }

    public function testBuildsDispatchAreaOriginScopeFilter(): void
    {
        [$sql, $params] = $this->builder->build(new AnalysisQuery(
            primaryDimensionKey: 'month',
            scopeCriteria: new StatisticsScopeCriteria(hospitalIds: null, dispatchAreaId: 10),
            periodBounds: new StatisticsPeriodBounds(null),
        ));

        self::assertStringContainsString('dispatch_area_id = :scope_dispatch_area_id', $sql);
        self::assertStringNotContainsString('hospital_id IN', $sql);
        self::assertSame(10, $params['scope_dispatch_area_id']);
    }

    public function testRejectsUnknownDimensionKey(): void
    {
        $this->expectException(UnknownAnalysisDimensionException::class);

        $this->builder->build(new AnalysisQuery(
            primaryDimensionKey: 'evil_column',
            scopeCriteria: StatisticsScopeCriteria::public(),
            periodBounds: new StatisticsPeriodBounds(null),
        ));
    }

    public function testSeriesDimensionAddsGroupBy(): void
    {
        [$sql] = $this->builder->build(new AnalysisQuery(
            primaryDimensionKey: 'month',
            scopeCriteria: StatisticsScopeCriteria::public(),
            periodBounds: new StatisticsPeriodBounds(null),
            seriesDimensionKey: 'urgency',
        ));

        self::assertStringContainsString('urgency_code AS series', $sql);
        self::assertStringContainsString('GROUP BY bucket, series', $sql);
    }

    public function testReferenceComparisonBindsTheHospitalIdsAsAnArray(): void
    {
        [$sql, $params, $types] = $this->builder->build(new AnalysisQuery(
            primaryDimensionKey: 'indication',
            scopeCriteria: StatisticsScopeCriteria::public(),
            periodBounds: new StatisticsPeriodBounds(null),
            seriesDimensionKey: ReferenceComparison::DIMENSION_KEY,
            referenceHospitalIds: [7, 3],
        ));

        self::assertStringContainsString("CASE WHEN a.hospital_id IN (:reference_hospitals) THEN a.hospital_id::text ELSE 'others' END AS series", $sql);
        self::assertStringNotContainsString('7', $sql, 'The ids are bound, never part of the SQL text.');
        self::assertSame([7, 3], $params['reference_hospitals']);
        self::assertSame(ArrayParameterType::INTEGER, $types['reference_hospitals']);
    }

    public function testCasesPerHospitalGroupsByHospitalWithoutMetrics(): void
    {
        [$sql, $params, $types] = $this->builder->buildCasesPerHospital(new AnalysisQuery(
            primaryDimensionKey: 'indication',
            scopeCriteria: StatisticsScopeCriteria::public(),
            periodBounds: new StatisticsPeriodBounds(null),
            seriesDimensionKey: ReferenceComparison::DIMENSION_KEY,
            metricKeys: ['mean_transport_time'],
            referenceHospitalIds: [7],
            excludedHospitalIds: [4, 5],
        ));

        self::assertStringContainsString('hospital_id AS hospital_id', $sql);
        self::assertStringContainsString('COUNT(*)::INT AS cases', $sql);
        self::assertStringContainsString('GROUP BY bucket, series, a.hospital_id', $sql);
        self::assertStringContainsString('hospital_id NOT IN (:excluded_hospital_ids)', $sql);
        self::assertStringNotContainsString('transport_time', $sql, 'Metrics do not change who contributes.');
        self::assertSame([4, 5], $params['excluded_hospital_ids']);
        self::assertSame(ArrayParameterType::INTEGER, $types['excluded_hospital_ids']);
    }

    public function testCasesPerHospitalOfTransportTimeBoxPlotsCountValidValuesOnly(): void
    {
        // #2862: the population of a transport-time box plot.
        $query = new AnalysisQuery(
            primaryDimensionKey: 'urgency',
            scopeCriteria: StatisticsScopeCriteria::public(),
            periodBounds: new StatisticsPeriodBounds(null),
        );

        [$sql] = $this->builder->buildCasesPerHospital($query->withValidTransportTimeOnly());
        [$withAll] = $this->builder->buildCasesPerHospitalWithAllAssignments($query->withValidTransportTimeOnly());
        [$plain] = $this->builder->buildCasesPerHospital($query);

        self::assertStringContainsString('a.arrival_at >= a.created_at', $sql);
        self::assertSame(2, substr_count($withAll, 'a.arrival_at >= a.created_at'), 'Scope and all assignments');
        self::assertStringNotContainsString('arrival_at', $plain);
    }

    public function testCasesInAllAssignmentsCountValidValuesOfTheMeasureOnly(): void
    {
        $factSources = new EncounterFactSourceRegistry([new class implements EncounterFactSourceProviderInterface {
            #[\Override]
            public static function factSources(): array
            {
                return [new EncounterFactSource(
                    pluginKey: 'stay',
                    key: 'stay.stay',
                    table: 'stay_facts',
                    label: new TranslatableMessage('stay'),
                    dimensions: [],
                    measures: [new FactMeasure('stay.minutes', 'minutes', new TranslatableMessage('minutes'))],
                    pluginRecord: true,
                )];
            }
        }]);
        $builder = new GenericAllocationAnalysisSqlBuilder(
            new AllocationPopulationSqlBuilder(new DimensionRegistry($factSources), new GenericAnalysisScopeSqlFilter(), new MeasureRegistry($factSources)),
            new MetricRegistry(),
        );
        $query = new AnalysisQuery(
            primaryDimensionKey: 'urgency',
            scopeCriteria: new StatisticsScopeCriteria([1]),
            periodBounds: new StatisticsPeriodBounds(null),
            measureKey: 'stay.minutes',
        );

        [$sql] = $builder->buildCasesPerHospitalWithAllAssignments($query);

        self::assertSame(2, substr_count($sql, 'fs1.minutes IS NOT NULL'), 'Scope and all assignments');
    }

    public function testCasesPerHospitalOfTheClinicalUnpivotQualifiesTheHospital(): void
    {
        [$sql] = $this->builder->buildCasesPerHospital(new AnalysisQuery(
            primaryDimensionKey: 'clinical_resources',
            scopeCriteria: StatisticsScopeCriteria::public(),
            periodBounds: new StatisticsPeriodBounds(null),
            excludedHospitalIds: [4],
        ));

        self::assertStringContainsString('a.hospital_id AS hospital_id', $sql);
        self::assertStringContainsString(' AS cases', $sql);
        self::assertStringContainsString('a.hospital_id NOT IN (:excluded_hospital_ids)', $sql);
    }

    public function testCasesByHospitalOfTheClinicalUnpivotCountsEveryAllocationOnce(): void
    {
        // #2905: one allocation with several indicators is one case of its hospital.
        [$sql] = $this->builder->buildCasesByHospital(new AnalysisQuery(
            primaryDimensionKey: 'clinical_resources',
            scopeCriteria: StatisticsScopeCriteria::public(),
            periodBounds: new StatisticsPeriodBounds(null),
        ));

        self::assertStringContainsString('COUNT(DISTINCT a.id) FILTER (WHERE', $sql);
        self::assertStringContainsString('GROUP BY a.hospital_id', $sql);
        self::assertStringNotContainsString('AS bucket', $sql);
    }

    public function testReferenceComparisonSeriesWithoutReferencesIsInvalid(): void
    {
        $this->expectException(InvalidAnalysisConfigurationException::class);

        $this->builder->build(new AnalysisQuery(
            primaryDimensionKey: 'indication',
            scopeCriteria: StatisticsScopeCriteria::public(),
            periodBounds: new StatisticsPeriodBounds(null),
            seriesDimensionKey: ReferenceComparison::DIMENSION_KEY,
        ));
    }

    public function testHospitalCohortDimensionUsesCaseExpression(): void
    {
        [$sql] = $this->builder->build(new AnalysisQuery(
            primaryDimensionKey: 'hospital_cohort',
            scopeCriteria: StatisticsScopeCriteria::public(),
            periodBounds: new StatisticsPeriodBounds(null),
        ));

        self::assertStringContainsString('CASE', $sql);
        self::assertStringContainsString("'urban_basic'", $sql);
        self::assertStringContainsString("'rural_basic'", $sql);
        self::assertStringContainsString('hospital_location_code', $sql);
        self::assertStringContainsString('hospital_tier_code', $sql);
    }

    public function testCohortScopeCriteriaAddsLocationAndTierFilters(): void
    {
        [$sql, $params] = $this->builder->build(new AnalysisQuery(
            primaryDimensionKey: 'month',
            scopeCriteria: new StatisticsScopeCriteria(
                [1, 2, 3],
                [AllocationStatsHospitalLocationProjectionCode::Rural->value],
                [AllocationStatsHospitalTierProjectionCode::Basic->value],
                new HospitalCohortKey(\App\Allocation\Domain\Enum\HospitalLocation::RURAL, \App\Allocation\Domain\Enum\HospitalTier::BASIC),
            ),
            periodBounds: new StatisticsPeriodBounds(null),
        ));

        self::assertStringContainsString('hospital_id IN (:scope_hospital_ids)', $sql);
        self::assertStringContainsString('hospital_location_code IN (:scope_location_codes)', $sql);
        self::assertStringContainsString('hospital_tier_code IN (:scope_tier_codes)', $sql);
        self::assertSame([1, 2, 3], $params['scope_hospital_ids']);
        self::assertSame(
            [AllocationStatsHospitalLocationProjectionCode::Rural->value],
            $params['scope_location_codes'],
        );
        self::assertSame(
            [AllocationStatsHospitalTierProjectionCode::Basic->value],
            $params['scope_tier_codes'],
        );
    }

    public function testExcludesAgeGroupUnknownWhenNullBucketsDisabled(): void
    {
        [$sql, $params] = $this->builder->build(new AnalysisQuery(
            primaryDimensionKey: 'month',
            scopeCriteria: StatisticsScopeCriteria::public(),
            periodBounds: new StatisticsPeriodBounds(null),
            seriesDimensionKey: 'age_group',
            includeNullBuckets: false,
        ));

        self::assertStringContainsString('age IS NOT NULL', $sql);
        self::assertStringContainsString('NOT IN (:exclude_null_bucket_age_group)', $sql);
        self::assertSame(['unknown'], $params['exclude_null_bucket_age_group']);
    }

    public function testIncludesTransportMetricsInSql(): void
    {
        [$sql] = $this->builder->build(new AnalysisQuery(
            primaryDimensionKey: 'department',
            scopeCriteria: StatisticsScopeCriteria::public(),
            periodBounds: new StatisticsPeriodBounds(null),
            metricKeys: ['count', 'median_transport_time', 'p90_transport_time'],
        ));

        self::assertStringContainsString('COUNT(*)::INT AS count', $sql);
        self::assertStringContainsString('PERCENTILE_CONT(0.5) WITHIN GROUP (ORDER BY CASE WHEN a.arrival_at >= a.created_at THEN EXTRACT(EPOCH FROM (a.arrival_at - a.created_at))', $sql);
        self::assertStringContainsString('PERCENTILE_CONT(0.9) WITHIN GROUP (ORDER BY CASE WHEN a.arrival_at >= a.created_at THEN EXTRACT(EPOCH FROM (a.arrival_at - a.created_at))', $sql);
        self::assertStringNotContainsString('age IS NOT NULL', $sql);
    }

    public function testIncludesRateMetricsInSql(): void
    {
        [$sql] = $this->builder->build(new AnalysisQuery(
            primaryDimensionKey: 'department',
            scopeCriteria: StatisticsScopeCriteria::public(),
            periodBounds: new StatisticsPeriodBounds(null),
            metricKeys: ['count', 'resus_rate'],
        ));

        self::assertStringContainsString('COUNT(*) FILTER (WHERE a.requires_resus IS TRUE)', $sql);
        self::assertStringContainsString('NULLIF(COUNT(*), 0)', $sql);
        self::assertStringContainsString('AS resus_rate', $sql);
    }

    public function testBuildsClinicalResourcesUnpivotSql(): void
    {
        [$sql] = $this->builder->build(new AnalysisQuery(
            primaryDimensionKey: 'clinical_resources',
            scopeCriteria: StatisticsScopeCriteria::public(),
            periodBounds: new StatisticsPeriodBounds(null),
            metricKeys: ['prevalence_rate'],
        ));

        self::assertStringContainsString('CROSS JOIN (VALUES (\'resus\'), (\'cathlab\')) AS i(indicator_key)', $sql);
        self::assertStringContainsString('i.indicator_key AS bucket', $sql);
        self::assertStringContainsString('a.requires_resus IS TRUE', $sql);
        self::assertStringContainsString('a.requires_cathlab IS TRUE', $sql);
        self::assertStringContainsString('AS prevalence_rate', $sql);
        self::assertStringContainsString('FROM allocation_stats_projection a', $sql);
    }

    public function testClinicalUnpivotQualifiesScopeColumnsWithoutBreakingParameterNames(): void
    {
        $from = new \DateTimeImmutable('2024-01-01 00:00:00');
        $to = new \DateTimeImmutable('2025-01-01 00:00:00');

        [$sql, $params] = $this->builder->build(new AnalysisQuery(
            primaryDimensionKey: 'clinical_resources',
            scopeCriteria: new StatisticsScopeCriteria([10, 20]),
            periodBounds: new StatisticsPeriodBounds($from, $to),
            metricKeys: ['prevalence_rate'],
        ));

        self::assertStringContainsString('a.hospital_id IN (:scope_hospital_ids)', $sql);
        self::assertStringContainsString('a.created_at >= :period_from', $sql);
        self::assertStringContainsString('a.created_at < :period_to_exclusive', $sql);
        self::assertStringNotContainsString(':scope_a.', $sql);
        self::assertSame([10, 20], $params['scope_hospital_ids']);
    }

    public function testBuildsClinicalResourcesAsSeriesColumn(): void
    {
        [$sql] = $this->builder->build(new AnalysisQuery(
            primaryDimensionKey: 'gender',
            scopeCriteria: StatisticsScopeCriteria::public(),
            periodBounds: new StatisticsPeriodBounds(null),
            seriesDimensionKey: 'clinical_resources',
            metricKeys: ['prevalence_rate'],
        ));

        self::assertStringContainsString('a.gender_code AS bucket', $sql);
        self::assertStringContainsString('i.indicator_key AS series', $sql);
        self::assertStringContainsString("CROSS JOIN (VALUES ('resus'), ('cathlab')) AS i(indicator_key)", $sql);
        self::assertStringContainsString('FROM allocation_stats_projection a', $sql);
        self::assertStringContainsString('AS prevalence_rate', $sql);
    }

    public function testBuildsClinicalFeaturesUnpivotSqlWithSeries(): void
    {
        [$sql] = $this->builder->build(new AnalysisQuery(
            primaryDimensionKey: 'clinical_features',
            scopeCriteria: StatisticsScopeCriteria::public(),
            periodBounds: new StatisticsPeriodBounds(null),
            seriesDimensionKey: 'gender',
            metricKeys: ['count', 'prevalence_rate'],
        ));

        self::assertStringContainsString('a.gender_code AS series', $sql);
        self::assertStringContainsString('GROUP BY bucket, series', $sql);
        self::assertStringContainsString('a.infection_id IS NOT NULL', $sql);
        self::assertStringContainsString('COUNT(*) FILTER (WHERE CASE i.indicator_key', $sql);
    }

    public function testEmptyHospitalScopeUsesImpossibleCondition(): void
    {
        [$sql] = $this->builder->build(new AnalysisQuery(
            primaryDimensionKey: 'month',
            scopeCriteria: new StatisticsScopeCriteria([]),
            periodBounds: new StatisticsPeriodBounds(null),
        ));

        self::assertStringContainsString('1 = 0', $sql);
    }

    public function testFilterValuesAreParameterizedAgainstInjection(): void
    {
        [$sql, $params] = $this->builder->build(new AnalysisQuery(
            primaryDimensionKey: 'month',
            scopeCriteria: StatisticsScopeCriteria::public(),
            periodBounds: new StatisticsPeriodBounds(null),
            filters: [
                new \App\Statistics\GenericAnalysis\Domain\DTO\AnalysisFilter(
                    dimensionKey: 'urgency',
                    operator: \App\Statistics\GenericAnalysis\Domain\Enum\AnalysisFilterOperator::Equals,
                    value: "'; DROP TABLE allocation_stats_projection; --",
                ),
            ],
        ));

        self::assertStringNotContainsString('DROP TABLE', $sql);
        self::assertContains("'; DROP TABLE allocation_stats_projection; --", $params);
    }

    public function testAggregateAgeGroupFilterUsesRawAgeCondition(): void
    {
        [$sql] = $this->builder->build(new AnalysisQuery(
            primaryDimensionKey: 'month',
            scopeCriteria: StatisticsScopeCriteria::public(),
            periodBounds: new StatisticsPeriodBounds(null),
            filters: [
                new \App\Statistics\GenericAnalysis\Domain\DTO\AnalysisFilter(
                    dimensionKey: 'age_group',
                    operator: \App\Statistics\GenericAnalysis\Domain\Enum\AnalysisFilterOperator::Equals,
                    value: 'over_80',
                ),
            ],
        ));

        self::assertStringContainsString('age >= 80', $sql);
        self::assertStringNotContainsString('filter_age_group', $sql);
    }

    public function testUnknownAgeGroupFilterSetsNoRestriction(): void
    {
        [$sql, $params] = $this->builder->build(new AnalysisQuery(
            primaryDimensionKey: 'month',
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
}
