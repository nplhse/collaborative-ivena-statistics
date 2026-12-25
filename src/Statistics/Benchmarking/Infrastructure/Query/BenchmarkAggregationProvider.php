<?php

declare(strict_types=1);

namespace App\Statistics\Benchmarking\Infrastructure\Query;

use App\Statistics\Application\DTO\StatisticsDrawerFilter;
use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\Statistics\Application\Mapping\AllocationStatsDayTimeBucketProjectionCode;
use App\Statistics\Application\Mapping\AllocationStatsGenderProjectionCode;
use App\Statistics\Application\Mapping\AllocationStatsUrgencyProjectionCode;
use App\Statistics\Application\Mapping\StatisticsAgeGroupBucketSql;
use App\Statistics\Application\Mapping\StatisticsTransportTimeBucketSql;
use App\Statistics\Application\Mapping\StatisticsTransportTimeSql;
use App\Statistics\Benchmarking\Application\Contract\BenchmarkAggregationProviderInterface;
use App\Statistics\Benchmarking\Infrastructure\Query\Dto\BenchmarkAggregationResult;
use App\Statistics\Benchmarking\Infrastructure\Query\Dto\BenchmarkDistributionRow;
use App\Statistics\Benchmarking\Infrastructure\Query\Dto\BenchmarkSideCounts;
use App\Statistics\Infrastructure\Query\GroupingSetMask;
use App\Statistics\Infrastructure\Query\Privacy\DualSideHospitals;
use App\Statistics\Infrastructure\Query\ProjectionDrawerFilterSql;
use App\Statistics\Infrastructure\Query\ProjectionFeatureQuery;
use App\Statistics\Infrastructure\Query\ProjectionResultCache;
use Doctrine\DBAL\Connection;

/**
 * Dual-scope benchmark aggregation in at most two SQL round-trips (four with the hospitals behind the cells).
 */
final readonly class BenchmarkAggregationProvider implements BenchmarkAggregationProviderInterface
{
    public function __construct(
        private Connection $connection,
        private ProjectionFeatureQuery $projectionFeatureQuery,
        private ProjectionResultCache $cache,
    ) {
    }

    /**
     * Cached until the projection changes, like {@see aggregateForOverview()} (#2316): the comparison side often covers
     * every projection row. Both periods are keyed by their first and last projection row
     * ({@see ProjectionResultCache::periodKey()}).
     */
    #[\Override]
    public function aggregate(
        StatisticsScopeCriteria $primaryScope,
        StatisticsPeriodBounds $primaryPeriod,
        StatisticsScopeCriteria $comparisonScope,
        StatisticsPeriodBounds $comparisonPeriod,
        ?StatisticsDrawerFilter $drawerFilter = null,
        bool $withHospitals = false,
    ): BenchmarkAggregationResult {
        if ($this->isEmptyScope($primaryScope) && $this->isEmptyScope($comparisonScope)) {
            return BenchmarkAggregationResult::empty();
        }

        return $this->cache->get(
            'benchmark_aggregation',
            [
                $primaryScope,
                $this->cache->periodKey($primaryPeriod->from, $primaryPeriod->toExclusive),
                $comparisonScope,
                $this->cache->periodKey($comparisonPeriod->from, $comparisonPeriod->toExclusive),
                $drawerFilter,
                $withHospitals,
            ],
            fn (): BenchmarkAggregationResult => $this->compute($primaryScope, $primaryPeriod, $comparisonScope, $comparisonPeriod, $drawerFilter, $withHospitals),
            ['indication_normalized'],
        );
    }

    private function compute(
        StatisticsScopeCriteria $primaryScope,
        StatisticsPeriodBounds $primaryPeriod,
        StatisticsScopeCriteria $comparisonScope,
        StatisticsPeriodBounds $comparisonPeriod,
        ?StatisticsDrawerFilter $drawerFilter,
        bool $withHospitals,
    ): BenchmarkAggregationResult {
        [$primaryPred, $primaryParams, $primaryTypes] = BenchmarkSqlFilter::buildSidePredicate(
            $primaryScope,
            $primaryPeriod,
            'primary',
        );
        [$comparisonPred, $comparisonParams, $comparisonTypes] = BenchmarkSqlFilter::buildSidePredicate(
            $comparisonScope,
            $comparisonPeriod,
            'comparison',
        );

        if ('1 = 0' === $primaryPred && '1 = 0' === $comparisonPred) {
            return BenchmarkAggregationResult::empty();
        }

        $params = array_merge($primaryParams, $comparisonParams);
        $types = array_merge($primaryTypes, $comparisonTypes);
        // No query of the full report joins another table, so it needs no predicates aliased to `p`.
        [$primaryPred, $comparisonPred, , , $params] = $this->applyDrawer(
            $drawerFilter,
            [$primaryPred, $comparisonPred, $primaryPred, $comparisonPred],
            $params,
        );

        $coreRow = $this->fetchCoreMetrics($primaryPred, $comparisonPred, $params, $types);
        [$distributionRows, $primaryRows, $comparisonRows] = $this->fetchDistributions($primaryPred, $comparisonPred, $params, $types, $withHospitals);

        if (!$withHospitals) {
            return new BenchmarkAggregationResult(
                $this->mapSideCounts($coreRow, 'primary'),
                $this->mapSideCounts($coreRow, 'comparison'),
                $distributionRows,
            );
        }

        [$primaryCore, $comparisonCore] = $this->fetchCoreHospitals($this->coreMetricConditions(), $primaryPred, $comparisonPred, $params, $types);

        return new BenchmarkAggregationResult(
            $this->mapSideCounts($coreRow, 'primary'),
            $this->mapSideCounts($coreRow, 'comparison'),
            $distributionRows,
            [...$primaryCore, ...$primaryRows],
            [...$comparisonCore, ...$comparisonRows],
        );
    }

    /**
     * Cached until the projection changes (#1196). Both periods end at "now" to the second, so each is keyed by its
     * first and last projection row ({@see ProjectionResultCache::periodKey()}).
     */
    #[\Override]
    public function aggregateForOverview(
        StatisticsScopeCriteria $primaryScope,
        StatisticsPeriodBounds $primaryPeriod,
        StatisticsScopeCriteria $comparisonScope,
        StatisticsPeriodBounds $comparisonPeriod,
        ?StatisticsDrawerFilter $drawerFilter = null,
        bool $withHospitals = false,
    ): BenchmarkAggregationResult {
        if ($this->isEmptyScope($primaryScope) && $this->isEmptyScope($comparisonScope)) {
            return BenchmarkAggregationResult::empty();
        }

        return $this->cache->get(
            'benchmark_overview_aggregation',
            [
                $primaryScope,
                $this->cache->periodKey($primaryPeriod->from, $primaryPeriod->toExclusive),
                $comparisonScope,
                $this->cache->periodKey($comparisonPeriod->from, $comparisonPeriod->toExclusive),
                $drawerFilter,
                $withHospitals,
            ],
            fn (): BenchmarkAggregationResult => $this->computeForOverview($primaryScope, $primaryPeriod, $comparisonScope, $comparisonPeriod, $drawerFilter, $withHospitals),
            ['indication_normalized'],
        );
    }

    private function computeForOverview(
        StatisticsScopeCriteria $primaryScope,
        StatisticsPeriodBounds $primaryPeriod,
        StatisticsScopeCriteria $comparisonScope,
        StatisticsPeriodBounds $comparisonPeriod,
        ?StatisticsDrawerFilter $drawerFilter,
        bool $withHospitals,
    ): BenchmarkAggregationResult {
        if ($this->isEmptyScope($primaryScope) && $this->isEmptyScope($comparisonScope)) {
            return BenchmarkAggregationResult::empty();
        }

        [$primaryPred, $primaryParams, $primaryTypes] = BenchmarkSqlFilter::buildSidePredicate(
            $primaryScope,
            $primaryPeriod,
            'primary',
        );
        [$comparisonPred, $comparisonParams, $comparisonTypes] = BenchmarkSqlFilter::buildSidePredicate(
            $comparisonScope,
            $comparisonPeriod,
            'comparison',
        );

        if ('1 = 0' === $primaryPred && '1 = 0' === $comparisonPred) {
            return BenchmarkAggregationResult::empty();
        }

        $params = array_merge($primaryParams, $comparisonParams);
        $types = array_merge($primaryTypes, $comparisonTypes);
        [$primaryPredAliased] = BenchmarkSqlFilter::buildSidePredicate($primaryScope, $primaryPeriod, 'primary', 'p');
        [$comparisonPredAliased] = BenchmarkSqlFilter::buildSidePredicate($comparisonScope, $comparisonPeriod, 'comparison', 'p');

        [$primaryPred, $comparisonPred, $primaryPredAliased, $comparisonPredAliased, $params] = $this->applyDrawer(
            $drawerFilter,
            [$primaryPred, $comparisonPred, $primaryPredAliased, $comparisonPredAliased],
            $params,
        );

        $coreRow = $this->fetchOverviewCoreMetrics($primaryPred, $comparisonPred, $params, $types);
        $distributionRows = $this->fetchOverviewDistributionRows(
            $primaryPredAliased,
            $comparisonPredAliased,
            $params,
            $types,
        );

        if (!$withHospitals) {
            return new BenchmarkAggregationResult(
                $this->mapSideCounts($coreRow, 'primary'),
                $this->mapSideCounts($coreRow, 'comparison'),
                $distributionRows,
            );
        }

        $conditions = array_intersect_key(
            $this->coreMetricConditions(),
            array_flip(['total', 'with_physician', 'resus', 'night_daytime', 'weekend', 'age_80_plus', 'age_valid', 'transport_valid']),
        );
        [$primaryCore, $comparisonCore] = $this->fetchCoreHospitals($conditions, $primaryPred, $comparisonPred, $params, $types);
        [$primaryRows, $comparisonRows] = $this->fetchIndicationHospitals($primaryPred, $comparisonPred, $params, $types);

        return new BenchmarkAggregationResult(
            $this->mapSideCounts($coreRow, 'primary'),
            $this->mapSideCounts($coreRow, 'comparison'),
            $distributionRows,
            [...$primaryCore, ...$primaryRows],
            [...$comparisonCore, ...$comparisonRows],
        );
    }

    /**
     * A drawer filter applies to both sides alike (#1039, #1041).
     *
     * @param array{string, string, string, string} $predicates primary, comparison, primary aliased `p`, comparison aliased `p`
     * @param array<string, mixed>                  $params
     *
     * @return array{string, string, string, string, array<string, mixed>}
     */
    private function applyDrawer(?StatisticsDrawerFilter $drawerFilter, array $predicates, array $params): array
    {
        [$primary, $comparison, $primaryAliased, $comparisonAliased] = $predicates;
        if (!$drawerFilter instanceof StatisticsDrawerFilter || !$drawerFilter->isActive()) {
            return [$primary, $comparison, $primaryAliased, $comparisonAliased, $params];
        }

        [$conditions, $drawerParams] = new ProjectionDrawerFilterSql()->apply($drawerFilter);
        [$conditionsAliased] = new ProjectionDrawerFilterSql()->apply($drawerFilter, 'p');

        return [
            $this->withConditions($primary, $conditions),
            $this->withConditions($comparison, $conditions),
            $this->withConditions($primaryAliased, $conditionsAliased),
            $this->withConditions($comparisonAliased, $conditionsAliased),
            [...$params, ...$drawerParams],
        ];
    }

    /**
     * @param list<string> $conditions
     */
    private function withConditions(string $predicate, array $conditions): string
    {
        return '('.implode(' AND ', [$predicate, ...$conditions]).')';
    }

    /**
     * @param array<string, mixed>                             $params
     * @param array<string, \Doctrine\DBAL\ArrayParameterType> $types
     *
     * @return array<string, mixed>
     */
    private function fetchCoreMetrics(
        string $primaryPred,
        string $comparisonPred,
        array $params,
        array $types,
    ): array {
        $countSelect = $this->dualCountSelectSql($primaryPred, $comparisonPred);

        $unionWhere = sprintf('(%s OR %s)', $primaryPred, $comparisonPred);
        $medianTransport = StatisticsTransportTimeSql::medianPreciseMinutes();
        $meanTransport = StatisticsTransportTimeSql::meanPreciseMinutes();

        $sql = <<<SQL
SELECT
    {$countSelect},
    PERCENTILE_CONT(0.5) WITHIN GROUP (ORDER BY age)
        FILTER (WHERE age IS NOT NULL AND {$primaryPred}) AS primary_median_age,
    PERCENTILE_CONT(0.5) WITHIN GROUP (ORDER BY age)
        FILTER (WHERE age IS NOT NULL AND {$comparisonPred}) AS comparison_median_age,
    {$medianTransport}
        FILTER (WHERE {$primaryPred}) AS primary_median_transport,
    {$medianTransport}
        FILTER (WHERE {$comparisonPred}) AS comparison_median_transport,
    {$meanTransport} FILTER (WHERE {$primaryPred}) AS primary_mean_transport,
    {$meanTransport} FILTER (WHERE {$comparisonPred}) AS comparison_mean_transport
FROM allocation_stats_projection
WHERE {$unionWhere}
SQL;

        $row = $this->connection->fetchAssociative($sql, $params, $types);

        return false === $row ? [] : $row;
    }

    /**
     * @param array<string, mixed>                             $params
     * @param array<string, \Doctrine\DBAL\ArrayParameterType> $types
     *
     * @return array<string, mixed>
     */
    private function fetchOverviewCoreMetrics(
        string $primaryPred,
        string $comparisonPred,
        array $params,
        array $types,
    ): array {
        $unionWhere = sprintf('(%s OR %s)', $primaryPred, $comparisonPred);
        $medianTransport = StatisticsTransportTimeSql::medianPreciseMinutes();
        $meanTransport = StatisticsTransportTimeSql::meanPreciseMinutes();
        $nightCode = AllocationStatsDayTimeBucketProjectionCode::Night->value;
        $countSelect = implode(",\n    ", [
            sprintf('COUNT(*) FILTER (WHERE true AND %s)::int AS primary_total', $primaryPred),
            sprintf('COUNT(*) FILTER (WHERE true AND %s)::int AS comparison_total', $comparisonPred),
            sprintf('COUNT(*) FILTER (WHERE is_with_physician = true AND %s)::int AS primary_with_physician', $primaryPred),
            sprintf('COUNT(*) FILTER (WHERE is_with_physician = true AND %s)::int AS comparison_with_physician', $comparisonPred),
            sprintf('COUNT(*) FILTER (WHERE requires_resus = true AND %s)::int AS primary_resus', $primaryPred),
            sprintf('COUNT(*) FILTER (WHERE requires_resus = true AND %s)::int AS comparison_resus', $comparisonPred),
            sprintf('COUNT(*) FILTER (WHERE day_time_bucket_code = %d AND %s)::int AS primary_night_daytime', $nightCode, $primaryPred),
            sprintf('COUNT(*) FILTER (WHERE day_time_bucket_code = %d AND %s)::int AS comparison_night_daytime', $nightCode, $comparisonPred),
            sprintf('COUNT(*) FILTER (WHERE created_weekday IN (6, 7) AND %s)::int AS primary_weekend', $primaryPred),
            sprintf('COUNT(*) FILTER (WHERE created_weekday IN (6, 7) AND %s)::int AS comparison_weekend', $comparisonPred),
            sprintf('COUNT(*) FILTER (WHERE age >= 80 AND %s)::int AS primary_age_80_plus', $primaryPred),
            sprintf('COUNT(*) FILTER (WHERE age >= 80 AND %s)::int AS comparison_age_80_plus', $comparisonPred),
            sprintf('COUNT(*) FILTER (WHERE age IS NOT NULL AND %s)::int AS primary_age_valid', $primaryPred),
            sprintf('COUNT(*) FILTER (WHERE age IS NOT NULL AND %s)::int AS comparison_age_valid', $comparisonPred),
            sprintf('COUNT(*) FILTER (WHERE %s AND %s)::int AS primary_transport_valid', StatisticsTransportTimeSql::validCondition(), $primaryPred),
            sprintf('COUNT(*) FILTER (WHERE %s AND %s)::int AS comparison_transport_valid', StatisticsTransportTimeSql::validCondition(), $comparisonPred),
        ]);

        $sql = <<<SQL
SELECT
    {$countSelect},
    PERCENTILE_CONT(0.5) WITHIN GROUP (ORDER BY age)
        FILTER (WHERE age IS NOT NULL AND {$primaryPred}) AS primary_median_age,
    PERCENTILE_CONT(0.5) WITHIN GROUP (ORDER BY age)
        FILTER (WHERE age IS NOT NULL AND {$comparisonPred}) AS comparison_median_age,
    {$medianTransport}
        FILTER (WHERE {$primaryPred}) AS primary_median_transport,
    {$medianTransport}
        FILTER (WHERE {$comparisonPred}) AS comparison_median_transport,
    {$meanTransport} FILTER (WHERE {$primaryPred}) AS primary_mean_transport,
    {$meanTransport} FILTER (WHERE {$comparisonPred}) AS comparison_mean_transport
FROM allocation_stats_projection
WHERE {$unionWhere}
SQL;

        $row = $this->connection->fetchAssociative($sql, $params, $types);

        return false === $row ? [] : $row;
    }

    /**
     * All distributions of the report in one pass over the projection (#2316), with one grouping set per dimension
     * instead of one scan per dimension. With the hospitals, every set is also grouped by hospital: the counts of a
     * cell are the sums over its hospitals, and the hospitals of a side are those with a case on that side, so no
     * second pass is needed.
     *
     * Same rows as one query per dimension: the four gender buckets always appear (0 when empty), the other dimensions
     * only with cases; a missing key forms no bucket, except the day-time or shift code of a heatmap cell (its label),
     * which then has no hospital cell.
     *
     * @param array<string, mixed>                             $params
     * @param array<string, \Doctrine\DBAL\ArrayParameterType> $types
     *
     * @return array{list<BenchmarkDistributionRow>, array<string, list<int>>, array<string, list<int>>} rows, then the
     *                                                                                                   hospitals per cell of each side
     */
    private function fetchDistributions(
        string $primaryPred,
        string $comparisonPred,
        array $params,
        array $types,
        bool $withHospitals,
    ): array {
        $unionWhere = sprintf('(%s OR %s)', $primaryPred, $comparisonPred);
        $ageBucketCase = StatisticsAgeGroupBucketSql::CASE_EXPRESSION;
        $transportTimeBucketCase = StatisticsTransportTimeBucketSql::CASE_EXPRESSION;
        $maleCode = AllocationStatsGenderProjectionCode::Male->value;
        $femaleCode = AllocationStatsGenderProjectionCode::Female->value;
        $otherCode = AllocationStatsGenderProjectionCode::Other->value;

        $keys = ['gender_key', 'age_key', 'transport_time_key', 'transport_type_code', 'day_time_bucket_code', 'shift_bucket_code', 'created_weekday', 'urgency_code', 'indication_normalized_id'];
        // Dimension => [key column, label column]; the heatmaps are keyed by weekday and labelled by the bucket code.
        $dimensions = [
            'gender' => ['gender_key', null],
            'age_group' => ['age_key', null],
            'transport_time' => ['transport_time_key', null],
            'transport_type' => ['transport_type_code', null],
            'day_time_bucket' => ['day_time_bucket_code', null],
            'shift_bucket' => ['shift_bucket_code', null],
            'urgency' => ['urgency_code', null],
            'day_time_heatmap' => ['created_weekday', 'day_time_bucket_code'],
            'shift_heatmap' => ['created_weekday', 'shift_bucket_code'],
            'indication' => ['indication_normalized_id', 'indication_name'],
        ];
        $dimensionBySet = [];
        $groupingSets = [];
        foreach ($dimensions as $dimension => [$keyColumn, $labelColumn]) {
            $columns = null === $labelColumn || 'indication_name' === $labelColumn ? [$keyColumn] : [$keyColumn, $labelColumn];
            $dimensionBySet[GroupingSetMask::of($keys, $columns)] = $dimension;
            $groupingSets[] = '('.implode(', ', $withHospitals ? ['hospital_id', ...$columns] : $columns).')';
        }
        $keyList = implode(', ', $keys);
        $hospitalColumn = $withHospitals ? 'hospital_id,' : '';
        $groupingSetList = implode(', ', $groupingSets);
        $indicationSet = GroupingSetMask::of($keys, ['indication_normalized_id']);

        $sql = <<<SQL
WITH keyed AS (
    SELECT
        hospital_id,
        ({$primaryPred}) AS is_primary,
        ({$comparisonPred}) AS is_comparison,
        CASE
            WHEN gender_code = {$maleCode} THEN 'male'
            WHEN gender_code = {$femaleCode} THEN 'female'
            WHEN gender_code = {$otherCode} THEN 'other'
            WHEN gender_code IS NULL THEN 'unknown'
        END AS gender_key,
        {$ageBucketCase} AS age_key,
        {$transportTimeBucketCase} AS transport_time_key,
        transport_type_code,
        day_time_bucket_code,
        shift_bucket_code,
        created_weekday,
        urgency_code,
        indication_normalized_id
    FROM allocation_stats_projection
    WHERE {$unionWhere}
),
grouped AS (
    SELECT
        GROUPING({$keyList}) AS grouping_set,
        {$hospitalColumn}
        {$keyList},
        COUNT(*) FILTER (WHERE is_primary)::int AS primary_count,
        COUNT(*) FILTER (WHERE is_comparison)::int AS comparison_count
    FROM keyed
    GROUP BY GROUPING SETS ({$groupingSetList})
)
SELECT g.*, n.name AS indication_name
FROM grouped g
LEFT JOIN indication_normalized n ON g.grouping_set = {$indicationSet} AND n.id = g.indication_normalized_id
SQL;

        $rows = $this->connection->fetchAllAssociative($sql, $params, $types);

        /** @var array<string, array<array-key, array{string, ?string, int, int}>> $cells dimension => cell => [key, label, primary, comparison]; PHP turns numeric cell keys into integers */
        $cells = array_fill_keys(array_keys($dimensions), []);
        $cells['gender'] = ['male' => ['male', null, 0, 0], 'female' => ['female', null, 0, 0], 'other' => ['other', null, 0, 0], 'unknown' => ['unknown', null, 0, 0]];
        $primaryHospitals = [];
        $comparisonHospitals = [];
        foreach ($rows as $row) {
            $dimension = $dimensionBySet[(int) $row['grouping_set']] ?? null;
            if (null === $dimension) {
                continue;
            }
            [$keyColumn, $labelColumn] = $dimensions[$dimension];
            $key = null === $row[$keyColumn] ? '' : (string) $row[$keyColumn];
            if ('' === $key || ('gender' === $dimension && !isset($cells['gender'][$key]))) {
                continue;
            }
            $label = null === $labelColumn || null === $row[$labelColumn] ? null : (string) $row[$labelColumn];
            $primary = (int) $row['primary_count'];
            $comparison = (int) $row['comparison_count'];
            $cellKey = $key.(null === $labelColumn || 'indication_name' === $labelColumn ? '' : "\0".($label ?? ''));
            [, , $primarySum, $comparisonSum] = $cells[$dimension][$cellKey] ?? [$key, $label, 0, 0];
            $cells[$dimension][$cellKey] = [$key, $label, $primarySum + $primary, $comparisonSum + $comparison];

            $heatmap = str_ends_with($dimension, '_heatmap');
            if (!$withHospitals || ($heatmap && null === $label)) {
                continue;
            }
            $hospitalCell = $dimension.'.'.$key.($heatmap ? '.'.$label : '');
            $primaryHospitals[$hospitalCell] ??= [];
            $comparisonHospitals[$hospitalCell] ??= [];
            $hospitalId = (int) $row['hospital_id'];
            if ($primary > 0) {
                $primaryHospitals[$hospitalCell][] = $hospitalId;
            }
            if ($comparison > 0) {
                $comparisonHospitals[$hospitalCell][] = $hospitalId;
            }
        }

        $result = [];
        foreach ($cells as $dimension => $buckets) {
            foreach ($buckets as [$key, $label, $primary, $comparison]) {
                $result[] = new BenchmarkDistributionRow($dimension, $key, $label, $primary, $comparison);
            }
        }

        return [$result, $this->sortedHospitals($primaryHospitals), $this->sortedHospitals($comparisonHospitals)];
    }

    /**
     * @param array<string, list<int>> $cells
     *
     * @return array<string, list<int>>
     */
    private function sortedHospitals(array $cells): array
    {
        foreach ($cells as $cell => $hospitalIds) {
            sort($hospitalIds);
            $cells[$cell] = $hospitalIds;
        }

        return $cells;
    }

    /**
     * @param array<string, mixed>                             $params
     * @param array<string, \Doctrine\DBAL\ArrayParameterType> $types
     *
     * @return list<BenchmarkDistributionRow>
     */
    private function fetchOverviewDistributionRows(
        string $primaryPredAliased,
        string $comparisonPredAliased,
        array $params,
        array $types,
    ): array {
        $sql = <<<SQL
SELECT 'indication' AS dimension, p.indication_normalized_id::text AS bucket_key, n.name AS bucket_label,
    COUNT(*) FILTER (WHERE ({$primaryPredAliased}))::int AS primary_count,
    COUNT(*) FILTER (WHERE ({$comparisonPredAliased}))::int AS comparison_count
FROM allocation_stats_projection p
LEFT JOIN indication_normalized n ON n.id = p.indication_normalized_id
WHERE ({$primaryPredAliased} OR {$comparisonPredAliased}) AND p.indication_normalized_id IS NOT NULL
GROUP BY p.indication_normalized_id, n.name
SQL;

        /** @var list<array{dimension:string,bucket_key:?string,bucket_label:?string,primary_count:int|string,comparison_count:int|string}> $rows */
        $rows = $this->connection->fetchAllAssociative($sql, $params, $types);

        $result = [];
        foreach ($rows as $row) {
            $bucketKey = $row['bucket_key'] ?? '';
            if ('' === $bucketKey) {
                continue;
            }

            $result[] = new BenchmarkDistributionRow(
                $row['dimension'],
                $bucketKey,
                $row['bucket_label'] ?? null,
                (int) $row['primary_count'],
                (int) $row['comparison_count'],
            );
        }

        return $result;
    }

    private function dualCountSelectSql(
        string $primaryPred,
        string $comparisonPred,
    ): string {
        $parts = [];
        foreach ($this->coreMetricConditions() as $alias => $condition) {
            $parts[] = sprintf(
                'COUNT(*) FILTER (WHERE %s AND %s)::int AS primary_%s',
                $condition,
                $primaryPred,
                $alias,
            );
            $parts[] = sprintf(
                'COUNT(*) FILTER (WHERE %s AND %s)::int AS comparison_%s',
                $condition,
                $comparisonPred,
                $alias,
            );
        }

        return implode(",\n    ", $parts);
    }

    /**
     * Count alias => condition of the core metrics.
     *
     * @return array<string, string>
     */
    private function coreMetricConditions(): array
    {
        $hasExtended = $this->projectionFeatureQuery->hasExtendedClinicalFeatureColumns();

        return [
            'total' => 'true',
            'with_physician' => 'is_with_physician = true',
            'resus' => 'requires_resus = true',
            'cathlab' => 'requires_cathlab = true',
            'cpr' => 'is_cpr = true',
            'ventilated' => 'is_ventilated = true',
            'shock' => $hasExtended ? 'is_shock = true' : 'false',
            'pregnant' => $hasExtended ? 'is_pregnant = true' : 'false',
            'work_accident' => $hasExtended ? 'is_work_accident = true' : 'false',
            'infectious' => 'infection_id IS NOT NULL',
            'urgency_emergency' => sprintf('urgency_code = %d', AllocationStatsUrgencyProjectionCode::Emergency->value),
            'urgency_inpatient' => sprintf('urgency_code = %d', AllocationStatsUrgencyProjectionCode::Inpatient->value),
            'urgency_outpatient' => sprintf('urgency_code = %d', AllocationStatsUrgencyProjectionCode::Outpatient->value),
            'night_daytime' => sprintf('day_time_bucket_code = %d', AllocationStatsDayTimeBucketProjectionCode::Night->value),
            'weekend' => 'created_weekday IN (6, 7)',
            'age_80_plus' => 'age >= 80',
            'male' => sprintf('gender_code = %d', AllocationStatsGenderProjectionCode::Male->value),
            'female' => sprintf('gender_code = %d', AllocationStatsGenderProjectionCode::Female->value),
            'gender_other' => sprintf('gender_code = %d', AllocationStatsGenderProjectionCode::Other->value),
            // The values the median age and the mean transport time rest on (#2869).
            'age_valid' => 'age IS NOT NULL',
            'transport_valid' => StatisticsTransportTimeSql::validCondition(),
        ];
    }

    /**
     * @param array<string, string>                            $conditions
     * @param array<string, mixed>                             $params
     * @param array<string, \Doctrine\DBAL\ArrayParameterType> $types
     *
     * @return array{array<string, list<int>>, array<string, list<int>>}
     */
    private function fetchCoreHospitals(array $conditions, string $primaryPred, string $comparisonPred, array $params, array $types): array
    {
        return DualSideHospitals::core($this->connection, $conditions, $primaryPred, $comparisonPred, $params, $types);
    }

    /**
     * @param array<string, mixed>                             $params
     * @param array<string, \Doctrine\DBAL\ArrayParameterType> $types
     *
     * @return array{array<string, list<int>>, array<string, list<int>>}
     */
    private function fetchIndicationHospitals(
        string $primaryPred,
        string $comparisonPred,
        array $params,
        array $types,
    ): array {
        $branches = ['indication' => ['indication_normalized_id::text', 'indication_normalized_id IS NOT NULL']];

        return DualSideHospitals::distribution($this->connection, $branches, $primaryPred, $comparisonPred, $params, $types);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function mapSideCounts(array $row, string $side): BenchmarkSideCounts
    {
        return new BenchmarkSideCounts(
            (int) ($row[sprintf('%s_total', $side)] ?? 0),
            (int) ($row[sprintf('%s_with_physician', $side)] ?? 0),
            (int) ($row[sprintf('%s_resus', $side)] ?? 0),
            (int) ($row[sprintf('%s_cathlab', $side)] ?? 0),
            (int) ($row[sprintf('%s_cpr', $side)] ?? 0),
            (int) ($row[sprintf('%s_ventilated', $side)] ?? 0),
            (int) ($row[sprintf('%s_shock', $side)] ?? 0),
            (int) ($row[sprintf('%s_pregnant', $side)] ?? 0),
            (int) ($row[sprintf('%s_work_accident', $side)] ?? 0),
            (int) ($row[sprintf('%s_infectious', $side)] ?? 0),
            (int) ($row[sprintf('%s_urgency_emergency', $side)] ?? 0),
            (int) ($row[sprintf('%s_urgency_inpatient', $side)] ?? 0),
            (int) ($row[sprintf('%s_urgency_outpatient', $side)] ?? 0),
            (int) ($row[sprintf('%s_night_daytime', $side)] ?? 0),
            (int) ($row[sprintf('%s_weekend', $side)] ?? 0),
            (int) ($row[sprintf('%s_age_80_plus', $side)] ?? 0),
            (int) ($row[sprintf('%s_male', $side)] ?? 0),
            (int) ($row[sprintf('%s_female', $side)] ?? 0),
            (int) ($row[sprintf('%s_gender_other', $side)] ?? 0),
            $this->toFloatOrNull($row[sprintf('%s_median_age', $side)] ?? null),
            $this->toFloatOrNull($row[sprintf('%s_median_transport', $side)] ?? null),
            $this->toFloatOrNull($row[sprintf('%s_mean_transport', $side)] ?? null),
            (int) ($row[sprintf('%s_age_valid', $side)] ?? 0),
            (int) ($row[sprintf('%s_transport_valid', $side)] ?? 0),
        );
    }

    private function isEmptyScope(StatisticsScopeCriteria $scope): bool
    {
        return \is_array($scope->hospitalIds) && [] === $scope->hospitalIds;
    }

    private function toFloatOrNull(mixed $value): ?float
    {
        if (null === $value || '' === $value) {
            return null;
        }

        return (float) $value;
    }
}
