<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\Application\TimeSeries;

use App\Allocation\Application\DTO\MyHospitals\CoveredPeriod;
use App\Allocation\Application\DTO\MyHospitals\HospitalDataSnapshot;
use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Application\TimeSeries\TimeSeriesDataLevel;
use App\Statistics\Application\TimeSeries\TimeSeriesDataLevelMap;
use App\Statistics\Application\TimeSeries\TimeSeriesGrain;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TimeSeriesDataLevelMapTest extends TestCase
{
    public function testMonthsOfOneHospitalWithAGap(): void
    {
        // Imports cover January to June and September to December 2024; July and August are not imported.
        // March has no allocation but is covered: a real zero. September starts on the 15th: partial.
        $map = TimeSeriesDataLevelMap::fromSnapshots(TimeSeriesGrain::Month, [
            $this->snapshot(1, [['2024-01-01', '2024-06-30'], ['2024-09-15', '2024-12-31']], ['2024-01' => 40, '2024-09' => 20]),
        ], true);

        self::assertSame(TimeSeriesDataLevel::Complete, $map->level('2024-01'));
        self::assertSame(TimeSeriesDataLevel::Complete, $map->level('2024-03'));
        self::assertSame(TimeSeriesDataLevel::Missing, $map->level('2024-07'));
        self::assertSame(TimeSeriesDataLevel::Missing, $map->level('2024-08'));
        self::assertSame(TimeSeriesDataLevel::Partial, $map->level('2024-09'));
        self::assertSame(TimeSeriesDataLevel::Complete, $map->level('2024-10'));
    }

    /**
     * @return iterable<string, array{?string, ?string, bool}>
     */
    public static function periods(): iterable
    {
        // Imports cover 1 January to 30 June and 15 September to 31 December 2024.
        yield 'whole year with the gap' => ['2024-01-01', '2025-01-01', true];
        yield 'before the gap' => ['2024-01-01', '2024-07-01', false];
        yield 'one day of the gap at the end' => ['2024-01-01', '2024-07-02', true];
        yield 'last day of the gap at the start' => ['2024-09-14 08:30', null, true];
        yield 'after the gap, open end' => ['2024-09-15 08:30', null, false];
        yield 'reaches beyond the last delivery' => ['2024-10-01', '2025-06-01', false];
        yield 'after the last delivery' => ['2025-02-01', '2025-03-01', false];
        yield 'whole history' => [null, null, true];
    }

    #[DataProvider('periods')]
    public function testAPeriodIsIncompleteWhenItTouchesAGapBetweenTwoDeliveries(?string $from, ?string $toExclusive, bool $expected): void
    {
        $snapshots = [$this->snapshot(1, [['2024-01-01', '2024-06-30'], ['2024-09-15', '2024-12-31']], ['2024-01' => 40], allocationCount: 900)];
        $period = new StatisticsPeriodBounds(
            null === $from ? null : new \DateTimeImmutable($from),
            null === $toExclusive ? null : new \DateTimeImmutable($toExclusive),
        );

        self::assertSame($expected, TimeSeriesDataLevelMap::fromSnapshots(TimeSeriesGrain::Month, $snapshots, true)->isIncomplete($period));
        self::assertFalse(TimeSeriesDataLevelMap::fromSnapshots(TimeSeriesGrain::Month, $snapshots, false)->isIncomplete($period));
    }

    public function testAShortGapDoesNotMakeAPeriodIncomplete(): void
    {
        // 30 allocations in 366 days: the gap of 10 days would have held less than one, so it is bridged.
        $snapshots = [$this->snapshot(1, [['2024-01-01', '2024-06-30'], ['2024-07-11', '2024-12-31']], [], allocationCount: 30)];

        self::assertFalse(TimeSeriesDataLevelMap::fromSnapshots(TimeSeriesGrain::Month, $snapshots, true)->isIncomplete(new StatisticsPeriodBounds(null)));
    }

    public function testOverlappingImportsCountOnce(): void
    {
        // 1–20 and 10–31 May together cover all 31 days.
        $map = TimeSeriesDataLevelMap::fromSnapshots(TimeSeriesGrain::Month, [
            $this->snapshot(1, [['2024-05-01', '2024-05-20'], ['2024-05-10', '2024-05-31']], ['2024-05' => 7]),
        ], true);

        self::assertSame(TimeSeriesDataLevel::Complete, $map->level('2024-05'));
    }

    public function testAllocationsWithoutAKnownImportPeriodArePartial(): void
    {
        $map = TimeSeriesDataLevelMap::fromSnapshots(TimeSeriesGrain::Month, [
            $this->snapshot(1, [], ['2024-04' => 3], '2024-04-10', '2024-04-12'),
        ], true);

        self::assertSame(TimeSeriesDataLevel::Partial, $map->level('2024-04'));
    }

    public function testAMonthBeforeTheFirstDataHasNoData(): void
    {
        $map = TimeSeriesDataLevelMap::fromSnapshots(TimeSeriesGrain::Month, [
            $this->snapshot(1, [['2024-03-01', '2024-12-31']], ['2024-03' => 5]),
        ], true);

        self::assertSame(TimeSeriesDataLevel::Missing, $map->level('2024-01'));
        self::assertSame(TimeSeriesDataLevel::Missing, $map->level('2025-02'));
    }

    public function testAHospitalThatJoinsLaterDoesNotMakeEarlierMonthsPartial(): void
    {
        // Hospital 1 delivers the whole year, hospital 2 starts in July.
        $map = TimeSeriesDataLevelMap::fromSnapshots(TimeSeriesGrain::Month, [
            $this->snapshot(1, [['2024-01-01', '2024-12-31']], ['2024-01' => 10]),
            $this->snapshot(2, [['2024-07-01', '2024-12-31']], ['2024-07' => 10]),
        ], true);

        self::assertSame(TimeSeriesDataLevel::Complete, $map->level('2024-02'));
        self::assertSame(TimeSeriesDataLevel::Complete, $map->level('2024-08'));
    }

    public function testAGapOfOneOfTwoHospitalsIsPartialWithDetailOnly(): void
    {
        // Hospital 2 has no import for March; with 900 allocations in 182 days it would have had about 153 there.
        $snapshots = [
            $this->snapshot(1, [['2024-01-01', '2024-06-30']], ['2024-03' => 10]),
            $this->snapshot(2, [['2024-01-01', '2024-02-29'], ['2024-04-01', '2024-06-30']], ['2024-01' => 10], allocationCount: 900),
        ];

        self::assertSame(TimeSeriesDataLevel::Partial, TimeSeriesDataLevelMap::fromSnapshots(TimeSeriesGrain::Month, $snapshots, true)->level('2024-03'));
        self::assertSame(TimeSeriesDataLevel::Complete, TimeSeriesDataLevelMap::fromSnapshots(TimeSeriesGrain::Month, $snapshots, false)->level('2024-03'));
    }

    public function testAMonthWithoutDataOfAnyHospitalIsMissingAlsoWithoutDetail(): void
    {
        $map = TimeSeriesDataLevelMap::fromSnapshots(TimeSeriesGrain::Month, [
            $this->snapshot(1, [['2024-01-01', '2024-02-29'], ['2024-04-01', '2024-06-30']], ['2024-01' => 10], allocationCount: 900),
            $this->snapshot(2, [['2024-01-01', '2024-02-29'], ['2024-04-01', '2024-06-30']], ['2024-01' => 10], allocationCount: 900),
        ], false);

        self::assertSame(TimeSeriesDataLevel::Missing, $map->level('2024-03'));
    }

    public function testAShortGapOfASmallHospitalIsBridged(): void
    {
        // 366 allocations in 2024 are 1 a day; 4 days without records between two imports would hold 4, below 5.
        $map = TimeSeriesDataLevelMap::fromSnapshots(TimeSeriesGrain::Month, [
            $this->snapshot(1, [['2024-01-01', '2024-03-27'], ['2024-04-01', '2024-12-31']], ['2024-03' => 31], allocationCount: 366),
        ], true);

        self::assertSame(TimeSeriesDataLevel::Complete, $map->level('2024-03'));
    }

    public function testAOneDayGapOfALargeHospitalCounts(): void
    {
        // 1,830 allocations in 2024 are 5 a day; one day without records between two imports would hold 5.
        $map = TimeSeriesDataLevelMap::fromSnapshots(TimeSeriesGrain::Month, [
            $this->snapshot(1, [['2024-01-01', '2024-03-31'], ['2024-04-02', '2024-12-31']], ['2024-04' => 150], allocationCount: 1830),
        ], true);

        self::assertSame(TimeSeriesDataLevel::Complete, $map->level('2024-03'));
        self::assertSame(TimeSeriesDataLevel::Partial, $map->level('2024-04'));
    }

    public function testDays(): void
    {
        $map = TimeSeriesDataLevelMap::fromSnapshots(TimeSeriesGrain::Day, [
            $this->snapshot(1, [['2024-12-01', '2024-12-10'], ['2024-12-20', '2024-12-31']], ['2024-12' => 30]),
        ], true);

        self::assertSame(TimeSeriesDataLevel::Complete, $map->level('2024-12-10'));
        self::assertSame(TimeSeriesDataLevel::Missing, $map->level('2024-12-15'));
        self::assertSame(TimeSeriesDataLevel::Complete, $map->level('2024-12-20'));
    }

    public function testNoHospitalMeansNoData(): void
    {
        self::assertSame(TimeSeriesDataLevel::Missing, TimeSeriesDataLevelMap::fromSnapshots(TimeSeriesGrain::Month, [], true)->level('2024-01'));
    }

    /**
     * @param list<array{string, string}> $periods
     * @param array<string, int>          $volumes
     */
    private function snapshot(int $id, array $periods, array $volumes, ?string $firstAllocation = null, ?string $lastAllocation = null, ?int $allocationCount = null): HospitalDataSnapshot
    {
        return new HospitalDataSnapshot(
            $id,
            $allocationCount ?? array_sum($volumes),
            null === $firstAllocation ? null : new \DateTimeImmutable($firstAllocation),
            null === $lastAllocation ? null : new \DateTimeImmutable($lastAllocation),
            $volumes,
            array_map(static fn (array $period): CoveredPeriod => new CoveredPeriod(new \DateTimeImmutable($period[0]), new \DateTimeImmutable($period[1])), $periods),
            \count($periods),
            0,
            0,
            0,
            0,
            null,
            [],
            [],
        );
    }
}
