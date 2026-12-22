<?php

declare(strict_types=1);

namespace App\Tests\Support\Statistics;

use App\Allocation\Domain\Entity\Hospital;
use App\Import\Domain\Entity\Import;
use App\Statistics\Application\Contract\AllocationStatsProjectionRebuildInterface;
use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\Statistics\GenericAnalysis\Domain\DTO\AnalysisQuery;
use App\Statistics\GenericAnalysis\Domain\DTO\AnalysisResultRow;
use App\Statistics\GenericAnalysis\Infrastructure\Query\GenericAllocationAnalysisQuery;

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
     * @return array<string, int> by value of the dimension
     */
    private function countAllocationsBy(Hospital $hospital, string $dimension): array
    {
        $counts = [];
        foreach (self::getContainer()->get(GenericAllocationAnalysisQuery::class)->execute($this->analysisOf($hospital, $dimension, null))->rows as $row) {
            self::assertInstanceOf(AnalysisResultRow::class, $row);
            $counts[(string) $row->bucket] = $row->countValue();
        }

        return $counts;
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

    private function analysisOf(Hospital $hospital, string $rows, ?string $columns): AnalysisQuery
    {
        return new AnalysisQuery(
            primaryDimensionKey: $rows,
            scopeCriteria: new StatisticsScopeCriteria([(int) $hospital->getId()]),
            periodBounds: new StatisticsPeriodBounds(null),
            seriesDimensionKey: $columns,
        );
    }
}
