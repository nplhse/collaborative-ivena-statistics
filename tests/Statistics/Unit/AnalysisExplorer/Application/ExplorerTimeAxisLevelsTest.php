<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\AnalysisExplorer\Application;

use App\Allocation\Application\Contracts\HospitalDataSnapshotReaderInterface;
use App\Allocation\Application\DTO\MyHospitals\CoveredPeriod;
use App\Allocation\Application\DTO\MyHospitals\HospitalDataSnapshot;
use App\Statistics\AnalysisExplorer\Application\Comparison\ScopeHospitalIdsReaderInterface;
use App\Statistics\AnalysisExplorer\Application\ExplorerTimeAxisLevels;
use App\Statistics\AnalysisExplorer\Domain\AnalysisQuery;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisAxisRef;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisResultRow;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisRunResult;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisTotals;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDataSourceKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDimensionGrain;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisMetricKey;
use App\Statistics\Application\CellSuppression\CellSuppressionViewer;
use App\Statistics\Application\Contract\HospitalAccessInterface;
use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\Statistics\Application\TimeSeries\TimeSeriesDataLevel;
use App\Statistics\Application\TimeSeries\TimeSeriesDataLevels;
use App\User\Domain\Entity\User;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * One hospital with 100 cases per day. It delivered 2024-01-01 to 2024-02-29, 2024-04-01 to 2024-04-15 and 2024-05-01
 * to 2024-06-10. March has no data, the second half of April is missing. Today is 2024-06-10.
 */
final class ExplorerTimeAxisLevelsTest extends TestCase
{
    private const array PERIODS = [['2024-01-01', '2024-02-29'], ['2024-04-01', '2024-04-15'], ['2024-05-01', '2024-06-10']];

    public function testAPeriodWithoutDataHasNoValueAndARealZeroStaysZero(): void
    {
        $result = $this->apply(AnalysisDimensionGrain::CalendarMonth, ['202401' => 3100, '202402' => 0, '202403' => 0, '202404' => 1500, '202405' => 3100, '202406' => 1000], admin: true);

        self::assertSame([3100, 0, null, 1500, 3100, 1000], array_map(static fn (AnalysisResultRow $row): int|float|null => $row->valueFor(AnalysisMetricKey::AllocationCount), $result->rows));
        self::assertSame(['complete', 'complete', 'missing', 'partial', 'complete', 'partial'], $this->levels($result));
    }

    public function testViewersOfForeignHospitalsSeeTheRunningPeriodButNotThePartialDelivery(): void
    {
        $result = $this->apply(AnalysisDimensionGrain::CalendarMonth, ['202403' => 0, '202404' => 1500, '202406' => 1000], admin: false);

        self::assertSame(['missing', 'complete', 'partial'], $this->levels($result));
    }

    public function testAWeekThatTheSelectionCutsOffIsIncomplete(): void
    {
        // 2024-02-01 is a Thursday of week 5, 2024-02-29 a Thursday of week 9.
        $result = $this->apply(AnalysisDimensionGrain::CalendarWeek, ['202405' => 400, '202406' => 700, '202409' => 400], admin: false, bounds: new StatisticsPeriodBounds(new \DateTimeImmutable('2024-02-01'), new \DateTimeImmutable('2024-03-01')));

        self::assertSame(['partial', 'complete', 'partial'], $this->levels($result));
    }

    public function testASeasonalMonthWithoutDataHasNoValueAndARealZeroStaysZero(): void
    {
        $result = $this->apply(AnalysisDimensionGrain::Month, ['2' => 0, '3' => 0], admin: true);

        self::assertSame([0, null], array_map(static fn (AnalysisResultRow $row): int|float|null => $row->valueFor(AnalysisMetricKey::AllocationCount), $result->rows));
        self::assertSame(['complete', 'missing'], $this->levels($result));
        self::assertSame('2024', $result->seasonalYears);
    }

    /**
     * Complete years: January 2023 and 2024, March 2022 to 2024, May 2022 and 2024. April 2023 is delivered in part, June
     * 2024 is running.
     *
     * @param list<string> $expected
     */
    #[TestWith([true, ['partial', 'complete', 'partial', 'partial', 'partial']])]
    #[TestWith([false, ['partial', 'complete', 'complete', 'partial', 'partial']])]
    public function testASeasonalMonthIsIncompleteWhenItLacksAYear(bool $admin, array $expected): void
    {
        $result = $this->apply(
            AnalysisDimensionGrain::Month,
            ['1' => 6200, '3' => 9300, '4' => 7500, '5' => 6200, '6' => 7000],
            $admin,
            periods: [['2022-03-01', '2023-04-15'], ['2023-06-01', '2024-06-10']],
        );

        self::assertSame($expected, $this->levels($result));
        self::assertSame('2022–2024', $result->seasonalYears);
    }

    public function testWeek53IsNotComparedWithTheOtherWeeks(): void
    {
        // Of these years only 2020 has a week 53.
        $result = $this->apply(AnalysisDimensionGrain::Week, ['10' => 2100, '53' => 700], admin: true, periods: [['2020-01-01', '2022-12-31']]);

        self::assertSame(['complete', 'complete'], $this->levels($result));
    }

    public function testASeasonalColumnAxisNamesOnlyTheYearsWithData(): void
    {
        $result = $this->apply(AnalysisDimensionGrain::Month, ['1' => 5], admin: true, periods: [['2020-01-01', '2020-12-31'], ['2022-01-01', '2024-06-10']], inColumns: true);

        self::assertSame('2020, 2022–2024', $result->seasonalYears);
        self::assertSame([], $result->dataLevels);
    }

    /**
     * @return list<string>
     */
    private function levels(AnalysisRunResult $result): array
    {
        return array_values(array_map(static fn (TimeSeriesDataLevel $level): string => $level->value, $result->dataLevels));
    }

    /**
     * @param array<array-key, int>       $counts  bucket => cases
     * @param list<array{string, string}> $periods delivered periods
     */
    private function apply(AnalysisDimensionGrain $grain, array $counts, bool $admin, ?StatisticsPeriodBounds $bounds = null, array $periods = self::PERIODS, bool $inColumns = false): AnalysisRunResult
    {
        $rows = [];
        foreach ($counts as $bucket => $count) {
            $rows[] = new AnalysisResultRow((string) $bucket, (string) $bucket, null, null, ['allocation_count' => $count]);
        }
        $time = AnalysisAxisRef::time($grain);
        $rowAxis = $inColumns ? AnalysisAxisRef::breakdown('gender') : $time;
        $columnAxis = $inColumns ? $time : null;
        $query = new AnalysisQuery(
            dataSourceKey: AnalysisDataSourceKey::Allocations,
            metricKeys: [AnalysisMetricKey::AllocationCount],
            visualMetricKey: AnalysisMetricKey::AllocationCount,
            rowAxis: $rowAxis,
            columnAxis: $columnAxis,
            scopeCriteria: StatisticsScopeCriteria::public(),
            periodBounds: $bounds ?? new StatisticsPeriodBounds(null),
        );

        return $this->timeAxisLevels($admin, $periods)->apply($query, new AnalysisRunResult('T', [AnalysisMetricKey::AllocationCount], AnalysisMetricKey::AllocationCount, $rowAxis, $columnAxis, $rows, new AnalysisTotals([])), new User());
    }

    /**
     * @param list<array{string, string}> $periods
     */
    private function timeAxisLevels(bool $admin, array $periods): ExplorerTimeAxisLevels
    {
        $hospitals = self::createStub(ScopeHospitalIdsReaderInterface::class);
        $hospitals->method('hospitalIds')->willReturn([1]);
        $snapshots = self::createStub(HospitalDataSnapshotReaderInterface::class);
        $snapshots->method('read')->willReturn([1 => new HospitalDataSnapshot(
            1,
            16200,
            null,
            null,
            ['2024-01' => 3100, '2024-02' => 2900, '2024-04' => 1500, '2024-05' => 3100, '2024-06' => 1000],
            array_map(
                static fn (array $period): CoveredPeriod => new CoveredPeriod(new \DateTimeImmutable($period[0]), new \DateTimeImmutable($period[1])),
                $periods,
            ),
            3, 0, 0, 0, 0, null, [], [],
        )]);
        $access = self::createStub(HospitalAccessInterface::class);
        $access->method('isAdminHospitalScopeUser')->willReturn($admin);
        $access->method('accessibleHospitalIds')->willReturn([]);

        return new ExplorerTimeAxisLevels(new TimeSeriesDataLevels($hospitals, $snapshots), new CellSuppressionViewer($access), new MockClock('2024-06-10 12:00:00'));
    }
}
