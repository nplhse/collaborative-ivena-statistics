<?php

declare(strict_types=1);

namespace App\Statistics\GenericAnalysis\Infrastructure\Query;

use App\Statistics\GenericAnalysis\Domain\DTO\AnalysisQuery;
use App\Statistics\GenericAnalysis\Domain\DTO\AnalysisResult;
use App\Statistics\GenericAnalysis\Domain\DTO\AnalysisResultRow;
use App\Statistics\GenericAnalysis\Domain\Enum\AnalysisDataSource;
use App\Statistics\GenericAnalysis\Domain\Enum\MetricComputationKind;
use App\Statistics\GenericAnalysis\Registry\MetricRegistry;
use Doctrine\DBAL\Connection;

/**
 * Executes generic analysis aggregations against allocation_stats_projection.
 */
final readonly class GenericAllocationAnalysisQuery
{
    public function __construct(
        private Connection $connection,
        private GenericAllocationAnalysisSqlBuilder $sqlBuilder,
        private MetricRegistry $metricRegistry,
    ) {
    }

    public function execute(AnalysisQuery $query): AnalysisResult
    {
        $metricKeys = $query->resolvedMetricKeys();
        $baseMetricKey = $query->dataSource->distributionBaseMetricKey();

        if ($this->hasEmptyHospitalScope($query)) {
            return new AnalysisResult(
                rows: [],
                grandTotal: 0,
                primaryDimensionKey: $query->primaryDimensionKey,
                metricKeys: $metricKeys,
                seriesDimensionKey: $query->seriesDimensionKey,
                includeNullBuckets: $query->includeNullBuckets,
                distributionBaseMetricKey: $baseMetricKey,
                dataSource: AnalysisDataSource::Allocations,
            );
        }

        [$sql, $params, $types] = $this->sqlBuilder->build($query);

        $raw = $this->connection->executeQuery($sql, $params, $types)->fetchAllAssociative();

        $sqlMetricKeys = $this->sqlMetricKeys($query);
        $rows = [];
        $grandTotal = 0;

        foreach ($raw as $row) {
            $metrics = $this->mapMetrics($row, $sqlMetricKeys);
            $grandTotal += (int) ($metrics[$baseMetricKey] ?? 0);
            $rows[] = new AnalysisResultRow(
                bucket: GenericAnalysisRowValues::bucket($row['bucket']),
                metrics: $metrics,
                series: \array_key_exists('series', $row) ? GenericAnalysisRowValues::bucket($row['series']) : null,
            );
        }

        return new AnalysisResult(
            rows: $rows,
            grandTotal: $grandTotal,
            primaryDimensionKey: $query->primaryDimensionKey,
            metricKeys: $metricKeys,
            seriesDimensionKey: $query->seriesDimensionKey,
            includeNullBuckets: $query->includeNullBuckets,
            distributionBaseMetricKey: $baseMetricKey,
            dataSource: AnalysisDataSource::Allocations,
        );
    }

    /**
     * Cases per bucket, series and hospital of the query's population (#1859).
     *
     * @return list<array{bucket: string|int|float|bool|null, series: string|int|float|bool|null, hospitalId: int, cases: int}>
     */
    public function casesPerHospital(AnalysisQuery $query): array
    {
        if ($this->hasEmptyHospitalScope($query)) {
            return [];
        }

        [$sql, $params, $types] = $this->sqlBuilder->buildCasesPerHospital($query);
        $rows = [];
        foreach ($this->connection->executeQuery($sql, $params, $types)->fetchAllAssociative() as $row) {
            $rows[] = [
                'bucket' => GenericAnalysisRowValues::bucket($row['bucket']),
                'series' => \array_key_exists('series', $row) ? GenericAnalysisRowValues::bucket($row['series']) : null,
                'hospitalId' => (int) $row['hospital_id'],
                'cases' => (int) $row['cases'],
            ];
        }

        return $rows;
    }

    /**
     * Cases per hospital of the query's population, each allocation counted once (#2905).
     *
     * @return array<int, int> hospital id => cases
     */
    public function casesByHospital(AnalysisQuery $query): array
    {
        if ($this->hasEmptyHospitalScope($query)) {
            return [];
        }

        [$sql, $params, $types] = $this->sqlBuilder->buildCasesByHospital($query);
        $cases = [];
        foreach ($this->connection->executeQuery($sql, $params, $types)->fetchAllAssociative() as $row) {
            $cases[(int) $row['hospital_id']] = (int) $row['cases'];
        }

        return $cases;
    }

    /**
     * @return list<string>
     */
    private function sqlMetricKeys(AnalysisQuery $query): array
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
     * @param array<string, mixed> $row
     * @param list<string>         $sqlMetricKeys
     *
     * @return array<string, int|float|null>
     */
    private function mapMetrics(array $row, array $sqlMetricKeys): array
    {
        $metrics = [];
        foreach ($sqlMetricKeys as $key) {
            if (!\array_key_exists($key, $row)) {
                continue;
            }
            $metrics[$key] = GenericAnalysisRowValues::metric($row[$key]);
        }

        $metrics['count'] ??= 0;

        return $metrics;
    }

    /**
     * Cases per hospital in the scope and in all assignments, read in one statement (ADR 058, #2836).
     *
     * @return array<int, array{scope: int, all: int}> hospital id => cases, only hospitals with cases in all assignments
     */
    public function casesPerHospitalWithAllAssignments(AnalysisQuery $query): array
    {
        if ($this->hasEmptyHospitalScope($query)) {
            return [];
        }

        [$sql, $params, $types] = $this->sqlBuilder->buildCasesPerHospitalWithAllAssignments($query);
        $cases = [];
        foreach ($this->connection->executeQuery($sql, $params, $types)->fetchAllAssociative() as $row) {
            $cases[(int) $row['hospital_id']] = ['scope' => (int) $row['in_scope'], 'all' => (int) $row['in_all']];
        }

        return $cases;
    }

    /**
     * The data basis per hospital (ADR 059): allocations of the scope with its filters, evaluated allocations, and the
     * total in all assignments (equal to the total unless it is read as well).
     *
     * @return array<int, array{total: int, included: int, all: int}> hospital id => counts
     */
    public function dataBasis(AnalysisQuery $query, bool $withAllAssignments): array
    {
        if ($this->hasEmptyHospitalScope($query)) {
            return [];
        }

        [$sql, $params, $types] = $this->sqlBuilder->buildDataBasis($query, $withAllAssignments);
        $counts = [];
        foreach ($this->connection->executeQuery($sql, $params, $types)->fetchAllAssociative() as $row) {
            $counts[(int) $row['hospital_id']] = ['total' => (int) $row['total'], 'included' => (int) $row['included'], 'all' => (int) $row['in_all']];
        }

        return $counts;
    }

    private function hasEmptyHospitalScope(AnalysisQuery $query): bool
    {
        $hospitalIds = $query->scopeCriteria->hospitalIds;

        return \is_array($hospitalIds) && [] === $hospitalIds;
    }
}
