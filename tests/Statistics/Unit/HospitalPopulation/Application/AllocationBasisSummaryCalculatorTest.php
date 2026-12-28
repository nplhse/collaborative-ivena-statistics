<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\HospitalPopulation\Application;

use App\Allocation\Domain\Enum\HospitalLocation;
use App\Allocation\Domain\Enum\HospitalSize;
use App\Allocation\Domain\Enum\HospitalTier;
use App\Statistics\Application\CellSuppression\CellSuppressionLabel;
use App\Statistics\HospitalPopulation\Application\AllocationBasisSummaryCalculator;
use App\Statistics\HospitalPopulation\Application\DescriptiveStatisticsCalculator;
use App\Statistics\HospitalPopulation\Application\DTO\AllocationCrossTableCell;
use App\Statistics\HospitalPopulation\Application\DTO\AllocationGroupStats;
use App\Statistics\HospitalPopulation\Application\DTO\HospitalPopulationSnapshot;
use App\Statistics\HospitalPopulation\Application\HospitalCategoryLabels;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\IdentityTranslator;

final class AllocationBasisSummaryCalculatorTest extends TestCase
{
    public function testSummarizesAllocationCounts(): void
    {
        $calculator = $this->calculator();
        $snapshots = [
            new HospitalPopulationSnapshot(1, 'A', 1, 'State A', 1, 'Area A', null, null, 100, HospitalSize::SMALL, HospitalTier::BASIC, HospitalLocation::RURAL, true, true, 10),
            new HospitalPopulationSnapshot(2, 'B', 1, 'State A', 1, 'Area A', null, null, 200, HospitalSize::LARGE, HospitalTier::FULL, HospitalLocation::URBAN, true, true, 30),
            new HospitalPopulationSnapshot(3, 'C', 2, 'State B', 2, 'Area B', null, null, 150, HospitalSize::MEDIUM, HospitalTier::EXTENDED, HospitalLocation::MIXED, false, false, 0),
        ];

        $summary = $calculator->calculate($snapshots, null);

        self::assertCount(3, $summary->bySize);
        self::assertCount(3, $summary->byTier);
        self::assertCount(3, $summary->byLocation);

        self::assertSame(10, $summary->bySize[0]->totalAllocations);
        self::assertSame(25.0, $summary->bySize[0]->sharePercent);
        self::assertSame(1, $summary->bySize[0]->hospitalCount);
        self::assertSame(0, $summary->bySize[1]->totalAllocations);
        self::assertSame(0.0, $summary->bySize[1]->sharePercent);

        self::assertSame(10, $summary->byTier[0]->totalAllocations);
        self::assertSame(30, $summary->byTier[2]->totalAllocations);
        self::assertSame(0, $summary->byTier[1]->totalAllocations);

        self::assertSame(10, $summary->byLocation[0]->totalAllocations);
        self::assertSame(0, $summary->byLocation[1]->totalAllocations);
        self::assertSame(30, $summary->byLocation[2]->totalAllocations);

        self::assertSame('stats.case_flow.size.small', $summary->bySize[0]->label);
        self::assertSame('stats.case_flow.tier.basic', $summary->byTier[0]->label);
        self::assertSame('stats.case_flow.location.rural', $summary->byLocation[0]->label);
        self::assertSame('stats.case_flow.location.rural', $summary->locationByTierCrossTable->rows[0]->label);
        self::assertSame('stats.case_flow.tier.basic', $summary->locationByTierCrossTable->columns[0]->label);
    }

    public function testCrossTablesIncludeEmptyCellsAndExcludeUnknownTier(): void
    {
        $calculator = $this->calculator();
        $snapshots = [
            new HospitalPopulationSnapshot(1, 'A', 1, 'State A', 1, 'Area A', null, null, 100, HospitalSize::SMALL, null, HospitalLocation::RURAL, true, true, 12),
            new HospitalPopulationSnapshot(2, 'B', 1, 'State A', 1, 'Area A', null, null, 200, HospitalSize::LARGE, HospitalTier::FULL, HospitalLocation::URBAN, true, true, 8),
        ];

        $summary = $calculator->calculate($snapshots, null);

        self::assertSame(0, $summary->byTier[0]->totalAllocations);
        self::assertSame(8, $summary->byTier[2]->totalAllocations);
        self::assertSame(40.0, $summary->byTier[2]->sharePercent);

        $fullUrbanCell = $summary->locationByTierCrossTable->rows[2]->cells[2];
        self::assertSame(8, $fullUrbanCell->totalAllocations);
        self::assertSame(1, $fullUrbanCell->hospitalCount);
        self::assertSame(8.0, $fullUrbanCell->meanPerHospital);
        self::assertSame(40.0, $fullUrbanCell->sharePercent);

        $basicRuralCell = $summary->locationByTierCrossTable->rows[0]->cells[0];
        self::assertSame(0, $basicRuralCell->totalAllocations);
        self::assertSame(0, $basicRuralCell->hospitalCount);
        self::assertNull($basicRuralCell->meanPerHospital);

        $largeFullCell = $summary->sizeByTierCrossTable->rows[2]->cells[2];
        self::assertSame(8, $largeFullCell->totalAllocations);
    }

    public function testHidesGroupsAndCellsWithFewerThanThreeHospitalsAndTheirComplements(): void
    {
        // Own hospital 1. Small/Basic/Rural: hospitals 1, 2, 3 (60 allocations); Medium/Extended/Mixed: 5, 6, 7 (180);
        // Large/Full/Urban: only the foreign hospital 4 (40). Total 280.
        $summary = $this->calculator()->calculate($this->snapshotsWithOneLargeHospital(), [1]);

        // Large, Full and Urban have one hospital. Each dimension adds up to the total, so the smallest shown group
        // with foreign hospitals (Small, Basic, Rural with 60) is hidden as well.
        foreach ([$summary->bySize, $summary->byTier, $summary->byLocation] as $groups) {
            $this->assertHiddenGroup($groups[0], 'stats.cell_suppression.complementary');
            self::assertSame(180, $groups[1]->totalAllocations);
            self::assertSame(3, $groups[1]->hospitalCount);
            self::assertSame(60.0, $groups[1]->meanPerHospital);
            // Three hospitals are fewer than ten: the median per hospital is not shown (#2821).
            self::assertNull($groups[1]->medianPerHospital);
            self::assertEqualsWithDelta(64.29, $groups[1]->sharePercent, 0.01); // 180 / 280
            $this->assertHiddenGroup($groups[2], 'stats.cell_suppression.hospitals');
        }

        // Rows are Small, Medium, Large (Rural, Mixed, Urban); columns Basic, Extended, Full. The row of a hidden
        // group hides its single cell with allocations as well.
        foreach ([$summary->sizeByTierCrossTable, $summary->locationByTierCrossTable] as $crossTable) {
            $this->assertHiddenCell($crossTable->rows[0]->cells[0], 'stats.cell_suppression.complementary');
            self::assertSame(180, $crossTable->rows[1]->cells[1]->totalAllocations);
            self::assertSame(3, $crossTable->rows[1]->cells[1]->hospitalCount);
            self::assertSame(60.0, $crossTable->rows[1]->cells[1]->meanPerHospital);
            $this->assertHiddenCell($crossTable->rows[2]->cells[2], 'stats.cell_suppression.hospitals');

            // Empty cells are shown.
            self::assertSame(0, $crossTable->rows[2]->cells[0]->totalAllocations);
            self::assertNull($crossTable->rows[2]->cells[0]->suppressionLabel);
        }
    }

    /**
     * Ten foreign Small/Basic/Rural hospitals with 1 to 10 allocations: median (5 + 6) / 2 = 5.5. With nine the median
     * per hospital is not shown to a restricted viewer, an administrator still sees it (#2821).
     */
    public function testTheMedianPerHospitalNeedsTenHospitals(): void
    {
        $snapshots = [];
        foreach (range(1, 10) as $id) {
            $snapshots[] = new HospitalPopulationSnapshot($id, 'H'.$id, 1, 'State A', 1, 'Area A', null, null, 100, HospitalSize::SMALL, HospitalTier::BASIC, HospitalLocation::RURAL, true, true, $id);
        }

        self::assertSame(5.5, $this->calculator()->calculate($snapshots, [99])->bySize[0]->medianPerHospital);
        self::assertNull($this->calculator()->calculate(\array_slice($snapshots, 0, 9), [99])->bySize[0]->medianPerHospital);
        self::assertSame(5.0, $this->calculator()->calculate(\array_slice($snapshots, 0, 9), null)->bySize[0]->medianPerHospital);
    }

    public function testShowsEveryGroupAndCellToViewersWithoutRestriction(): void
    {
        $summary = $this->calculator()->calculate($this->snapshotsWithOneLargeHospital(), null);

        self::assertSame(60, $summary->bySize[0]->totalAllocations);
        self::assertSame(40, $summary->bySize[2]->totalAllocations);
        self::assertSame(1, $summary->bySize[2]->hospitalCount);
        self::assertNull($summary->bySize[2]->suppressionLabel);
        self::assertSame(40, $summary->sizeByTierCrossTable->rows[2]->cells[2]->totalAllocations);
        self::assertNull($summary->sizeByTierCrossTable->rows[2]->cells[2]->suppressionLabel);
    }

    public function testShowsGroupsOfTheViewersOwnHospitals(): void
    {
        // Hospital 4 is the viewer's own: Large/Full/Urban holds only own hospitals and is shown, nothing is hidden.
        $summary = $this->calculator()->calculate($this->snapshotsWithOneLargeHospital(), [4]);

        self::assertSame([60, 180, 40], array_map(static fn (AllocationGroupStats $group): ?int => $group->totalAllocations, $summary->bySize));
        self::assertSame([60, 180, 40], array_map(static fn (AllocationGroupStats $group): ?int => $group->totalAllocations, $summary->byTier));
        self::assertSame(40, $summary->locationByTierCrossTable->rows[2]->cells[2]->totalAllocations);
    }

    private function calculator(): AllocationBasisSummaryCalculator
    {
        return new AllocationBasisSummaryCalculator(new DescriptiveStatisticsCalculator(), new CellSuppressionLabel(new IdentityTranslator()), new HospitalCategoryLabels(new IdentityTranslator()));
    }

    /**
     * @return list<HospitalPopulationSnapshot>
     */
    private function snapshotsWithOneLargeHospital(): array
    {
        $snapshot = static fn (int $id, HospitalSize $size, HospitalTier $tier, HospitalLocation $location, int $allocations): HospitalPopulationSnapshot => new HospitalPopulationSnapshot(
            $id, 'H'.$id, 1, 'State A', 1, 'Area A', null, null, 100, $size, $tier, $location, true, true, $allocations,
        );

        return [
            $snapshot(1, HospitalSize::SMALL, HospitalTier::BASIC, HospitalLocation::RURAL, 10),
            $snapshot(2, HospitalSize::SMALL, HospitalTier::BASIC, HospitalLocation::RURAL, 20),
            $snapshot(3, HospitalSize::SMALL, HospitalTier::BASIC, HospitalLocation::RURAL, 30),
            $snapshot(4, HospitalSize::LARGE, HospitalTier::FULL, HospitalLocation::URBAN, 40),
            $snapshot(5, HospitalSize::MEDIUM, HospitalTier::EXTENDED, HospitalLocation::MIXED, 50),
            $snapshot(6, HospitalSize::MEDIUM, HospitalTier::EXTENDED, HospitalLocation::MIXED, 60),
            $snapshot(7, HospitalSize::MEDIUM, HospitalTier::EXTENDED, HospitalLocation::MIXED, 70),
        ];
    }

    private function assertHiddenGroup(AllocationGroupStats $group, string $label): void
    {
        self::assertSame($label, $group->suppressionLabel);
        self::assertNull($group->totalAllocations);
        self::assertNull($group->sharePercent);
        self::assertNull($group->hospitalCount);
        self::assertNull($group->meanPerHospital);
        self::assertNull($group->medianPerHospital);
    }

    private function assertHiddenCell(AllocationCrossTableCell $cell, string $label): void
    {
        self::assertSame($label, $cell->suppressionLabel);
        self::assertNull($cell->totalAllocations);
        self::assertNull($cell->sharePercent);
        self::assertNull($cell->hospitalCount);
        self::assertNull($cell->meanPerHospital);
    }
}
