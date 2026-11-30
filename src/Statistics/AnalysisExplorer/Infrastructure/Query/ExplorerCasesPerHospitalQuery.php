<?php

declare(strict_types=1);

namespace App\Statistics\AnalysisExplorer\Infrastructure\Query;

use App\Statistics\AnalysisExplorer\Application\Comparison\ExplorerCasesPerHospitalReaderInterface;
use App\Statistics\AnalysisExplorer\Application\ExplorerQueryMapperRegistry;
use App\Statistics\AnalysisExplorer\Domain\AnalysisQuery;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDataSourceKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisMetricKey;
use App\Statistics\GenericAnalysis\Infrastructure\Query\GenericAllocationAnalysisQuery;
use App\Statistics\GenericAnalysis\Infrastructure\Query\GenericHospitalAnalysisQuery;

/**
 * Maps a count-only copy of the explorer query and reads it grouped by hospital (#1859): profiles and derived metrics
 * do not change who contributes, and every metric maps cleanly. One read per query and request.
 */
final class ExplorerCasesPerHospitalQuery implements ExplorerCasesPerHospitalReaderInterface
{
    /** @var array<string, array<int, int>> */
    private array $memo = [];

    public function __construct(
        private readonly ExplorerQueryMapperRegistry $queryMapperRegistry,
        private readonly GenericAllocationAnalysisQuery $allocationQuery,
        private readonly GenericHospitalAnalysisQuery $hospitalQuery,
    ) {
    }

    #[\Override]
    public function casesByHospital(AnalysisQuery $query): array
    {
        $countQuery = $this->countQuery($query);

        return $this->memo[serialize($countQuery)] ??= $this->fetch($countQuery);
    }

    /**
     * @return array<int, int>
     */
    private function fetch(AnalysisQuery $query): array
    {
        $gaQuery = $this->queryMapperRegistry->map($query);
        $rows = AnalysisDataSourceKey::Hospitals === $query->dataSourceKey
            ? $this->hospitalQuery->casesPerHospital($gaQuery)
            : $this->allocationQuery->casesPerHospital($gaQuery);

        $cases = [];
        foreach ($rows as $row) {
            $cases[$row['hospitalId']] = ($cases[$row['hospitalId']] ?? 0) + $row['cases'];
        }

        return $cases;
    }

    private function countQuery(AnalysisQuery $query): AnalysisQuery
    {
        $metric = AnalysisDataSourceKey::Hospitals === $query->dataSourceKey
            ? AnalysisMetricKey::HospitalCount
            : AnalysisMetricKey::AllocationCount;

        return new AnalysisQuery(
            dataSourceKey: $query->dataSourceKey,
            metricKeys: [$metric],
            visualMetricKey: $metric,
            rowAxis: $query->rowAxis,
            columnAxis: $query->columnAxis,
            scopeCriteria: $query->scopeCriteria,
            periodBounds: $query->periodBounds,
            hospitalPopulationMode: $query->hospitalPopulationMode,
            filters: $query->filters,
            referenceHospitalIds: $query->referenceHospitalIds,
            excludedHospitalIds: $query->excludedHospitalIds,
        );
    }
}
