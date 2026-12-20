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
    /** @var array<string, list<array{bucket: string, series: ?string, hospitalId: int, cases: int}>> */
    private array $memo = [];

    /** @var array<string, array<int, int>> */
    private array $byHospitalMemo = [];

    /** @var array<string, array<int, array{scope: int, all: int}>> */
    private array $withAllMemo = [];

    public function __construct(
        private readonly ExplorerQueryMapperRegistry $queryMapperRegistry,
        private readonly GenericAllocationAnalysisQuery $allocationQuery,
        private readonly GenericHospitalAnalysisQuery $hospitalQuery,
    ) {
    }

    #[\Override]
    public function casesByHospital(AnalysisQuery $query): array
    {
        if (AnalysisDataSourceKey::Allocations === $query->dataSourceKey) {
            // #2905: an allocation in several buckets (clinical indicator axes) counts once.
            $countQuery = $this->countQuery($query);

            return $this->byHospitalMemo[serialize($countQuery)] ??= $this->allocationQuery
                ->casesByHospital($this->queryMapperRegistry->map($countQuery));
        }

        $cases = [];
        foreach ($this->cells($query) as $cell) {
            $cases[$cell['hospitalId']] = ($cases[$cell['hospitalId']] ?? 0) + $cell['cases'];
        }

        return $cases;
    }

    #[\Override]
    public function casesByHospitalWithAllAssignments(AnalysisQuery $query): array
    {
        if (AnalysisDataSourceKey::Allocations !== $query->dataSourceKey) {
            throw new \LogicException('The remainder check only reads the allocations data source.');
        }

        $countQuery = $this->countQuery($query);

        return $this->withAllMemo[serialize($countQuery)] ??= $this->allocationQuery
            ->casesPerHospitalWithAllAssignments($this->queryMapperRegistry->map($countQuery));
    }

    #[\Override]
    public function cells(AnalysisQuery $query): array
    {
        $countQuery = $this->countQuery($query);

        return $this->memo[serialize($countQuery)] ??= $this->fetch($countQuery);
    }

    /**
     * @return list<array{bucket: string, series: ?string, hospitalId: int, cases: int}>
     */
    private function fetch(AnalysisQuery $query): array
    {
        $gaQuery = $this->queryMapperRegistry->map($query);
        $rows = AnalysisDataSourceKey::Hospitals === $query->dataSourceKey
            ? $this->hospitalQuery->casesPerHospital($gaQuery)
            : $this->allocationQuery->casesPerHospital($gaQuery);

        $cells = [];
        foreach ($rows as $row) {
            // The same string keys as ExplorerAllocationResultMapper.
            $cells[] = [
                'bucket' => (string) $row['bucket'],
                'series' => null === $row['series'] || '' === $row['series'] ? null : (string) $row['series'],
                'hospitalId' => $row['hospitalId'],
                'cases' => $row['cases'],
            ];
        }

        return $cells;
    }

    private function hasAllocationFigures(AnalysisQuery $query): bool
    {
        return array_any([$query->visualMetricKey, ...$query->metricKeys], fn ($metricKey) => $metricKey->isHospitalAllocationFigure());
    }

    private function countQuery(AnalysisQuery $query): AnalysisQuery
    {
        $metric = match (true) {
            AnalysisDataSourceKey::Hospitals !== $query->dataSourceKey => AnalysisMetricKey::AllocationCount,
            // Allocation figures count only hospitals with allocations, each with its allocations as cases (#2821).
            $this->hasAllocationFigures($query) => AnalysisMetricKey::TotalAllocations,
            default => AnalysisMetricKey::HospitalCount,
        };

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
