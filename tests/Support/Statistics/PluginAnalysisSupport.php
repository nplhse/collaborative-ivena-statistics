<?php

declare(strict_types=1);

namespace App\Tests\Support\Statistics;

use App\Allocation\Domain\Entity\Hospital;
use App\Import\Domain\Entity\Import;
use App\Statistics\AnalysisExplorer\Application\SavedExplorerViewLoader;
use App\Statistics\Application\Contract\AllocationStatsProjectionRebuildInterface;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\DTO\StatisticsFilterPeriod;
use App\Statistics\Application\DTO\StatisticsFilterScope;
use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\Statistics\Domain\Entity\SavedExplorerView;
use App\Statistics\GenericAnalysis\Domain\DTO\AnalysisFilter;
use App\Statistics\GenericAnalysis\Domain\DTO\AnalysisQuery;
use App\Statistics\GenericAnalysis\Domain\DTO\AnalysisResultRow;
use App\Statistics\GenericAnalysis\Domain\Enum\AnalysisFilterOperator;
use App\Statistics\GenericAnalysis\Infrastructure\Query\GenericAllocationAnalysisQuery;
use App\Statistics\Infrastructure\Repository\SavedExplorerViewRepository;
use App\User\Domain\Entity\User;

/**
 * Lets the tests of a plugin count allocations by the dimensions of its fact sources (ADR 059) without naming the
 * query classes of the application. Needs a booted kernel.
 */
trait PluginAnalysisSupport
{
    private function projectAllocations(Import $import): void
    {
        self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class)->rebuildForImport((int) $import->getId());
    }

    /**
     * Counts the allocations of the hospital over all time.
     *
     * @param array<string, string> $filters required value by dimension
     *
     * @return array<string, int> by value of the dimension
     */
    private function countAllocationsBy(Hospital $hospital, string $dimension, array $filters = []): array
    {
        $counts = [];
        foreach ($this->analysisRows($this->analysisOf($hospital, $dimension, null, $filters)) as $row) {
            $counts[(string) $row->bucket] = $row->countValue();
        }

        return $counts;
    }

    /**
     * Counts the allocations of the hospital over all time by two dimensions. A cell without allocations is left out.
     *
     * @return array<string, array<string, int>> by value of the rows and value of the columns
     */
    private function countAllocationsByTwo(Hospital $hospital, string $rows, string $columns): array
    {
        $counts = [];
        foreach ($this->analysisRows($this->analysisOf($hospital, $rows, $columns)) as $row) {
            $counts[(string) $row->bucket][(string) $row->series] = $row->countValue();
        }

        return $counts;
    }

    /**
     * Whether the viewer may open a saved analysis of the hospital with these rows and columns. Stores the analysis.
     */
    private function maySeeSavedAnalysis(User $viewer, Hospital $hospital, string $rows, string $columns): bool
    {
        $scope = ['group' => 'my_hospitals', 'detail' => (string) $hospital->getId()];
        $view = new SavedExplorerView(slug: uniqid('plugin-analysis-'), title: 'Plugin analysis', category: 'Test', configJson: [
            'schemaVersion' => 5,
            'dataSource' => 'allocations',
            'query' => [
                'scope' => $scope,
                'period' => ['type' => 'all_time', 'year' => null, 'quarter' => null, 'month' => null],
                'metrics' => ['allocation_count'],
                'visualMetric' => 'allocation_count',
                'rows' => ['dimension' => $rows, 'grain' => 'total'],
                'columns' => ['dimension' => $columns, 'grain' => 'total'],
            ],
            'presentation' => ['chartType' => 'grouped_bar'],
            'title' => 'Plugin analysis',
        ]);
        $view->setCreatedBy($viewer);
        self::getContainer()->get(SavedExplorerViewRepository::class)->save($view);

        $result = self::getContainer()->get(SavedExplorerViewLoader::class)->load($view->getSlug(), new StatisticsFilter(
            scope: StatisticsFilterScope::Hospital,
            hospitalId: (int) $hospital->getId(),
            cohortType: null,
            period: StatisticsFilterPeriod::AllTime,
        ), $viewer);
        self::assertFalse($result->notFound);

        return !$result->usedFallback;
    }

    /**
     * The data basis of an analysis with rows and columns: all allocations and those with a value on both axes.
     *
     * @return array{total: int, included: int}
     */
    private function dataBasisOf(Hospital $hospital, string $rows, string $columns): array
    {
        $basis = self::getContainer()->get(GenericAllocationAnalysisQuery::class)->dataBasis($this->analysisOf($hospital, $rows, $columns), false)[(int) $hospital->getId()] ?? null;
        self::assertNotNull($basis);

        return ['total' => $basis['total'], 'included' => $basis['included']];
    }

    /**
     * @return list<AnalysisResultRow>
     */
    private function analysisRows(AnalysisQuery $query): array
    {
        $rows = [];
        foreach (self::getContainer()->get(GenericAllocationAnalysisQuery::class)->execute($query)->rows as $row) {
            self::assertInstanceOf(AnalysisResultRow::class, $row);
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * @param array<string, string> $filters
     */
    private function analysisOf(Hospital $hospital, string $rows, ?string $columns, array $filters = []): AnalysisQuery
    {
        return new AnalysisQuery(
            primaryDimensionKey: $rows,
            scopeCriteria: new StatisticsScopeCriteria([(int) $hospital->getId()]),
            periodBounds: new StatisticsPeriodBounds(null),
            seriesDimensionKey: $columns,
            filters: array_map(
                static fn (string $dimension, string $value): AnalysisFilter => new AnalysisFilter($dimension, AnalysisFilterOperator::Equals, $value),
                array_keys($filters),
                array_values($filters),
            ),
        );
    }
}
