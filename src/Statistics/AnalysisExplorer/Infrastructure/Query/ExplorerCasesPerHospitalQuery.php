<?php

declare(strict_types=1);

namespace App\Statistics\AnalysisExplorer\Infrastructure\Query;

use App\Statistics\AnalysisExplorer\Application\Comparison\ExplorerCasesPerHospitalReaderInterface;
use App\Statistics\AnalysisExplorer\Application\ExplorerQueryMapperRegistry;
use App\Statistics\AnalysisExplorer\Domain\AnalysisQuery;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDataSourceKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisMetricKey;
use App\Statistics\GenericAnalysis\Domain\DTO\AnalysisQuery as GenericAnalysisQuery;
use App\Statistics\GenericAnalysis\Infrastructure\Query\GenericAllocationAnalysisQuery;
use App\Statistics\GenericAnalysis\Infrastructure\Query\GenericHospitalAnalysisQuery;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Maps a count-only copy of the explorer query and reads it grouped by hospital (#1859): profiles and derived metrics
 * do not change who contributes, and every metric maps cleanly. One read per query and request. Transport-time box
 * plots only count allocations with a valid transport time, the values they are drawn from (#2862).
 */
final class ExplorerCasesPerHospitalQuery implements ExplorerCasesPerHospitalReaderInterface, ResetInterface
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

    /** A worker keeps the service between messages: the privacy rules must not check an older data state (#1801). */
    #[\Override]
    public function reset(): void
    {
        $this->memo = [];
        $this->byHospitalMemo = [];
        $this->withAllMemo = [];
    }

    #[\Override]
    public function casesByHospital(AnalysisQuery $query): array
    {
        if (AnalysisDataSourceKey::Allocations === $query->dataSourceKey) {
            // #2905: an allocation in several buckets (clinical indicator axes) counts once.
            $gaQuery = $this->countQuery($query);

            return $this->byHospitalMemo[serialize($gaQuery)] ??= $this->allocationQuery->casesByHospital($gaQuery);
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

        $gaQuery = $this->countQuery($query);

        return $this->withAllMemo[serialize($gaQuery)] ??= $this->allocationQuery->casesPerHospitalWithAllAssignments($gaQuery);
    }

    #[\Override]
    public function cells(AnalysisQuery $query): array
    {
        $gaQuery = $this->countQuery($query);

        return $this->memo[serialize([$query->dataSourceKey, $gaQuery])] ??= $this->fetch($query->dataSourceKey, $gaQuery);
    }

    #[\Override]
    public function dataBasis(AnalysisQuery $query, bool $withAllAssignments): array
    {
        if (AnalysisDataSourceKey::Allocations !== $query->dataSourceKey) {
            throw new \LogicException('The data basis only reads the allocations data source.');
        }

        return $this->allocationQuery->dataBasis($this->countQuery($query), $withAllAssignments);
    }

    /**
     * @return list<array{bucket: string, series: ?string, hospitalId: int, cases: int}>
     */
    private function fetch(AnalysisDataSourceKey $dataSourceKey, GenericAnalysisQuery $gaQuery): array
    {
        $rows = AnalysisDataSourceKey::Hospitals === $dataSourceKey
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

    private function countQuery(AnalysisQuery $query): GenericAnalysisQuery
    {
        $metric = match (true) {
            AnalysisDataSourceKey::Hospitals !== $query->dataSourceKey => AnalysisMetricKey::AllocationCount,
            // Allocation figures count only hospitals with allocations, each with its allocations as cases (#2821).
            $this->hasAllocationFigures($query) => AnalysisMetricKey::TotalAllocations,
            default => AnalysisMetricKey::HospitalCount,
        };

        $gaQuery = $this->queryMapperRegistry->map(new AnalysisQuery(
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
        ));

        return match (true) {
            AnalysisMetricKey::TransportTimeDistribution === $query->visualMetricKey => $gaQuery->withValidTransportTimeOnly(),
            AnalysisMetricKey::MeasureDistribution === $query->visualMetricKey && null !== $query->measureKey => $gaQuery->withMeasure($query->measureKey),
            default => $gaQuery,
        };
    }
}
