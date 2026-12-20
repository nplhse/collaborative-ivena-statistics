<?php

declare(strict_types=1);

namespace App\Statistics\GenericAnalysis\Infrastructure\Query;

use App\Statistics\GenericAnalysis\Domain\DTO\AnalysisDimension;
use App\Statistics\GenericAnalysis\Domain\DTO\AnalysisQuery;
use App\Statistics\GenericAnalysis\Domain\Enum\HospitalMetricClass;
use App\Statistics\GenericAnalysis\Domain\Enum\HospitalPopulationMode;
use App\Statistics\GenericAnalysis\Domain\Enum\MetricComputationKind;
use App\Statistics\GenericAnalysis\Domain\HospitalAnalysisConstants;
use App\Statistics\GenericAnalysis\Registry\DimensionRegistry;
use App\Statistics\GenericAnalysis\Registry\MetricRegistry;
use Doctrine\DBAL\ArrayParameterType;

/**
 * @phpstan-type SqlBuildResult array{0: string, 1: array<string, mixed>, 2: array<string, mixed>}
 */
final readonly class GenericHospitalAnalysisSqlBuilder
{
    public function __construct(
        private DimensionRegistry $dimensionRegistry,
        private MetricRegistry $metricRegistry,
        private GenericHospitalScopeSqlFilter $hospitalScopeSqlFilter,
        private GenericAnalysisScopeSqlFilter $allocationScopeSqlFilter,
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
     * Hospitals per bucket and series of the same hospital population as {@see self::build()} (#1859):
     * selects bucket, series (when set), hospital_id and cases: 1 per hospital for master data, the hospital's
     * allocations in the period when the query has allocation figures (#2821).
     *
     * @return SqlBuildResult
     */
    public function buildCasesPerHospital(AnalysisQuery $query): array
    {
        return $this->compose($query, true);
    }

    /**
     * @return SqlBuildResult
     */
    private function compose(AnalysisQuery $query, bool $perHospital): array
    {
        $primary = $this->dimensionRegistry->get($query->primaryDimensionKey);
        $series = null !== $query->seriesDimensionKey
            ? $this->dimensionRegistry->get($query->seriesDimensionKey)
            : null;

        $bucketExpr = $primary->selectExpression();
        $seriesExpr = $series?->selectExpression();

        $selectParts = [
            sprintf('%s AS bucket', $bucketExpr),
        ];
        $groupParts = ['bucket'];

        if (null !== $seriesExpr) {
            $selectParts[] = sprintf('%s AS series', $seriesExpr);
            $groupParts[] = 'series';
        }

        // Allocation figures describe only hospitals with allocations in the period, the whole query included (#2821).
        $withAllocationsOnly = $this->hasAllocationFigures($query);

        if ($perHospital) {
            $selectParts[] = 'h.id AS hospital_id';
            $selectParts[] = $withAllocationsOnly ? 'SUM(alloc.cnt)::INT AS cases' : '1 AS cases';
            // h.id, not the alias: GROUP BY prefers the input column alloc.hospital_id, which is null without cases.
            $groupParts[] = 'h.id';
        }

        foreach ($perHospital ? [] : $this->sqlAggregateMetricKeys($query) as $metricKey) {
            $metric = $this->metricRegistry->get($metricKey);
            if (null === $metric->sqlSelectExpression) {
                continue;
            }

            $selectParts[] = $metric->sqlSelectExpression;
        }

        [$conditions, $params] = $this->hospitalScopeSqlFilter->applyHospitalScope($query->scopeCriteria);
        $types = $this->hospitalScopeSqlFilter->parameterTypes($params);

        if (HospitalPopulationMode::Participating === $query->hospitalPopulationMode) {
            $conditions[] = 'h.is_participating = true';
        }

        if (!$query->includeNullBuckets) {
            $this->appendExcludeNullConditions($conditions, $params, $types, $primary);
            if ($series instanceof AnalysisDimension) {
                $this->appendExcludeNullConditions($conditions, $params, $types, $series);
            }
        }

        $fromParts = [
            'hospital h',
            'INNER JOIN state s ON s.id = h.state_id',
            'INNER JOIN dispatch_area da ON da.id = h.dispatch_area_id',
        ];

        [$allocSql, $allocParams, $allocTypes] = $this->buildAllocationSubquery($query);
        $fromParts[] = sprintf('%s JOIN (%s) alloc ON alloc.hospital_id = h.id', $withAllocationsOnly ? 'INNER' : 'LEFT', $allocSql);
        $params = array_merge($params, $allocParams);
        $types = array_merge($types, $allocTypes);

        $sql = sprintf(
            "SELECT\n    %s\nFROM %s\nWHERE %s\nGROUP BY %s\nORDER BY %s",
            implode(",\n    ", $selectParts),
            implode("\n", $fromParts),
            implode(' AND ', $conditions),
            implode(', ', $groupParts),
            implode(', ', $groupParts),
        );

        return [$sql, $params, $types];
    }

    /**
     * @return SqlBuildResult
     */
    private function buildAllocationSubquery(AnalysisQuery $query): array
    {
        [$conditions, $params] = $this->allocationScopeSqlFilter->applyScopeAndPeriod(
            $query->scopeCriteria,
            $query->periodBounds,
        );
        $types = $this->allocationScopeSqlFilter->parameterTypes($params);

        $sql = sprintf(
            'SELECT hospital_id, COUNT(*)::int AS cnt FROM %s WHERE %s GROUP BY hospital_id',
            $this->allocationScopeSqlFilter->tableName(),
            implode(' AND ', $conditions),
        );

        return [$sql, $params, $types];
    }

    private function hasAllocationFigures(AnalysisQuery $query): bool
    {
        return array_any($query->resolvedMetricKeys(), fn (string $metricKey): bool => HospitalMetricClass::AllocationDerived === $this->metricRegistry->get($metricKey)->hospitalMetricClass);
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

    /**
     * @param list<string>         $conditions
     * @param array<string, mixed> $params
     * @param array<string, mixed> $types
     */
    private function appendExcludeNullConditions(
        array &$conditions,
        array &$params,
        array &$types,
        AnalysisDimension $dimension,
    ): void {
        if (HospitalAnalysisConstants::POPULATION_GROUP_DIMENSION_KEY === $dimension->key) {
            return;
        }

        $expr = $dimension->selectExpression();
        $paramKey = 'exclude_null_'.$dimension->key;

        if (null !== $dimension->requiresNonNullSourceColumn) {
            $conditions[] = sprintf('%s IS NOT NULL', $dimension->requiresNonNullSourceColumn);
        } else {
            $conditions[] = sprintf('%s IS NOT NULL', $expr);
        }

        if ([] !== $dimension->nullBucketKeys) {
            $conditions[] = sprintf('%s NOT IN (:%s)', $expr, $paramKey);
            $params[$paramKey] = $dimension->nullBucketKeys;
            $types[$paramKey] = ArrayParameterType::STRING;
        }
    }
}
