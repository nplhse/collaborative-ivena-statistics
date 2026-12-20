<?php

declare(strict_types=1);

namespace App\Statistics\GenericAnalysis\Infrastructure\Query;

use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\Statistics\GenericAnalysis\Domain\AllocationProjection;
use App\Statistics\GenericAnalysis\Domain\DTO\AnalysisQuery;
use App\Statistics\GenericAnalysis\Domain\Enum\MetricComputationKind;
use App\Statistics\GenericAnalysis\Registry\MetricRegistry;

/**
 * Builds parameterized SQL for generic allocation_stats_projection aggregations on the population of
 * {@see AllocationPopulationSqlBuilder}.
 *
 * @phpstan-type SqlBuildResult array{0: string, 1: array<string, mixed>, 2: array<string, mixed>}
 */
final readonly class GenericAllocationAnalysisSqlBuilder
{
    public function __construct(
        private AllocationPopulationSqlBuilder $populationSqlBuilder,
        private MetricRegistry $metricRegistry,
    ) {
    }

    /**
     * @return SqlBuildResult
     */
    public function build(AnalysisQuery $query): array
    {
        return $this->compose($query, false);
    }

    /**
     * Cases per bucket, series and hospital with the same population as {@see self::build()}: scope, period,
     * filters, the axes' null conditions and the indicator unpivot (#1859). Feeds the comparison rule and the
     * small-cell rule; selects bucket, series (when set), hospital_id and cases.
     *
     * @return SqlBuildResult
     */
    public function buildCasesPerHospital(AnalysisQuery $query): array
    {
        return $this->compose($query, true);
    }

    /**
     * Cases per hospital with the same population as {@see self::buildCasesPerHospital()}, each allocation counted
     * once (#2905): with a clinical indicator axis an allocation falls into several buckets, so the per-bucket counts
     * do not add up to allocations. Feeds the comparison rule; selects hospital_id and cases.
     *
     * @return SqlBuildResult
     */
    public function buildCasesByHospital(AnalysisQuery $query): array
    {
        return $this->compose($query, true, hospitalOnly: true);
    }

    /**
     * Cases per hospital in the query's scope and in all assignments, with the same population otherwise (ADR 058,
     * #2836): both counts of {@see self::buildCasesByHospital()} in one statement, so that they rest on the same data
     * state. Selects hospital_id, in_scope and in_all.
     *
     * @return SqlBuildResult
     */
    public function buildCasesPerHospitalWithAllAssignments(AnalysisQuery $query): array
    {
        [$scopeSql, $scopeParams, $scopeTypes] = $this->buildCasesByHospital($query);
        [$allSql, $allParams, $allTypes] = $this->buildCasesByHospital($this->withAllAssignments($query));

        $sql = sprintf(
            "WITH in_scope AS (\n%s\n), in_all AS (\n%s\n)\n"
            ."SELECT hospital_id, SUM(in_scope)::INT AS in_scope, SUM(in_all)::INT AS in_all\n"
            ."FROM (\n    SELECT hospital_id, cases AS in_scope, 0 AS in_all FROM in_scope\n"
            ."    UNION ALL\n    SELECT hospital_id, 0, cases FROM in_all\n) AS counts\n"
            ."GROUP BY hospital_id\nORDER BY hospital_id",
            $scopeSql,
            $allSql,
        );

        // Both parts use the same parameter names for the same values; the scope adds its own.
        return [$sql, $scopeParams + $allParams, $scopeTypes + $allTypes];
    }

    /**
     * @return SqlBuildResult
     */
    private function compose(AnalysisQuery $query, bool $perHospital, bool $hospitalOnly = false): array
    {
        $population = $this->populationSqlBuilder->build($query);
        $usesUnpivot = $population->usesUnpivot();

        $selectParts = [sprintf('%s AS bucket', $population->bucketExpression())];
        $groupParts = ['bucket'];

        $seriesExpr = $population->seriesExpression();
        if (null !== $seriesExpr) {
            $selectParts[] = sprintf('%s AS series', $seriesExpr);
            $groupParts[] = 'series';
        }

        if ($hospitalOnly) {
            $selectParts = [];
            $groupParts = [];
        }

        if ($perHospital) {
            $selectParts[] = sprintf('%s AS hospital_id', AllocationProjection::column('hospital_id'));
            $groupParts[] = AllocationProjection::column('hospital_id');
            $selectParts[] = match (true) {
                !$usesUnpivot => 'COUNT(*)::INT AS cases',
                $hospitalOnly => sprintf(
                    'COUNT(DISTINCT %s) FILTER (WHERE %s)::INT AS cases',
                    AllocationProjection::column('id'),
                    $population->indicatorMatchCondition(),
                ),
                default => sprintf('COUNT(*) FILTER (WHERE %s)::INT AS cases', $population->indicatorMatchCondition()),
            };
        }

        foreach ($perHospital ? [] : $this->sqlAggregateMetricKeys($query) as $metricKey) {
            if ($usesUnpivot) {
                $selectParts[] = match ($metricKey) {
                    'count' => sprintf('COUNT(*) FILTER (WHERE %s)::INT AS count', $population->indicatorMatchCondition()),
                    'prevalence_rate' => sprintf(
                        '(COUNT(*) FILTER (WHERE %s)::DOUBLE PRECISION / NULLIF(COUNT(*), 0) * 100)::DOUBLE PRECISION AS prevalence_rate',
                        $population->indicatorMatchCondition(),
                    ),
                    default => $this->metricRegistry->get($metricKey)->sqlSelectExpression
                        ?? throw new \LogicException(sprintf('Metric "%s" is not supported for clinical indicator dimensions.', $metricKey)),
                };
                continue;
            }

            $metric = $this->metricRegistry->get($metricKey);
            if (null !== $metric->sqlSelectExpression) {
                $selectParts[] = $metric->sqlSelectExpression;
            }
        }

        $sql = sprintf(
            "SELECT\n    %s\nFROM %s\nWHERE %s\nGROUP BY %s\nORDER BY %s",
            implode(",\n    ", $selectParts),
            $population->from,
            $population->where(),
            implode(', ', $groupParts),
            implode(', ', $groupParts),
        );

        return [$sql, $population->params, $population->types];
    }

    private function withAllAssignments(AnalysisQuery $query): AnalysisQuery
    {
        return new AnalysisQuery(
            primaryDimensionKey: $query->primaryDimensionKey,
            scopeCriteria: StatisticsScopeCriteria::public(),
            periodBounds: $query->periodBounds,
            seriesDimensionKey: $query->seriesDimensionKey,
            metricKeys: $query->metricKeys,
            visualMetricKey: $query->visualMetricKey,
            filters: $query->filters,
            includeNullBuckets: $query->includeNullBuckets,
            dataSource: $query->dataSource,
            hospitalPopulationMode: $query->hospitalPopulationMode,
            referenceHospitalIds: $query->referenceHospitalIds,
            excludedHospitalIds: $query->excludedHospitalIds,
            validTransportTimeOnly: $query->validTransportTimeOnly,
        );
    }

    /**
     * @return list<string>
     */
    private function sqlAggregateMetricKeys(AnalysisQuery $query): array
    {
        $keys = [];
        foreach ($query->resolvedMetricKeys() as $metricKey) {
            $metric = $this->metricRegistry->get($metricKey);
            if (MetricComputationKind::SqlAggregate === $metric->computationKind) {
                $keys[] = $metricKey;
            }
        }

        return $keys;
    }
}
