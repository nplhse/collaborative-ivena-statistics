<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\ClosureAnalytics\Application\DTO;

use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\DTO\StatisticsFilterPeriod;
use App\Statistics\Application\DTO\StatisticsFilterScope;
use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\Statistics\Application\TimeSeries\TimeSeriesGrain;
use App\Statistics\ClosureAnalytics\Application\ClosureMonthCoverage;
use App\Statistics\ClosureAnalytics\Application\DTO\ClosureAnalyticsCriteria;
use App\Statistics\ClosureAnalytics\Application\DTO\ClosureDevelopmentSeries;
use App\Statistics\ClosureAnalytics\Application\DTO\ClosureTimeBucket;
use PHPUnit\Framework\TestCase;

/**
 * "Now" is 15 July 2026. Hospital 1 has imports for March, May, June and July, hospital 2 for March to June.
 */
final class ClosureDevelopmentSeriesTest extends TestCase
{
    public function testAYearHasGapsWithoutImportsAndEndsBeforeTheRunningMonth(): void
    {
        $series = $this->series(
            ['2026-03' => 60, '2026-04' => 30, '2026-06' => 90, '2026-07' => 45, '2026-08' => 0],
            new StatisticsPeriodBounds(new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2027-01-01')),
        );

        self::assertSame(['2026-01', '2026-02', '2026-03', '2026-04', '2026-05', '2026-06'], $series->labels);
        self::assertSame([null, null, 60, 30, 0, 90], $series->closedMinutes);
        self::assertSame(['missing', 'missing', 'complete', 'partial', 'complete', 'complete'], $series->levels);
        self::assertSame(4, $series->pointsWithData());
    }

    public function testAllTimeBeginsWithTheFirstImport(): void
    {
        $series = $this->series(['2026-06' => 90], new StatisticsPeriodBounds(null));

        self::assertSame(['2026-03', '2026-04', '2026-05', '2026-06'], $series->labels);
        self::assertSame([0, 0, 0, 90], $series->closedMinutes);
    }

    public function testAPeriodWithOnlyTheRunningMonthHasNoPoint(): void
    {
        $series = $this->series(
            ['2026-07' => 45],
            new StatisticsPeriodBounds(new \DateTimeImmutable('2026-07-01'), new \DateTimeImmutable('2026-10-01')),
        );

        self::assertSame([], $series->labels);
        self::assertSame(0, $series->pointsWithData());
    }

    public function testDaysOfTheRunningMonthEndToday(): void
    {
        $series = $this->series(
            ['2026-07-02' => 45, '2026-07-16' => 0],
            new StatisticsPeriodBounds(new \DateTimeImmutable('2026-07-01'), new \DateTimeImmutable('2026-08-01')),
            TimeSeriesGrain::Day,
        );

        self::assertCount(15, $series->labels);
        self::assertSame('2026-07-15', $series->labels[14]);
        self::assertSame([0, 45, 0], \array_slice($series->closedMinutes, 0, 3));
    }

    public function testWithoutAnImportPeriodThereIsNoPoint(): void
    {
        $series = ClosureDevelopmentSeries::create(
            [new ClosureTimeBucket('2026-05', 0, 60, 60, 0, 1)],
            $this->criteria(new StatisticsPeriodBounds(null), TimeSeriesGrain::Month),
            new ClosureMonthCoverage([]),
            new \DateTimeImmutable('2026-07-15 10:00:00'),
        );

        self::assertSame([], $series->labels);
    }

    /**
     * @param array<string, int> $minutes
     */
    private function series(array $minutes, StatisticsPeriodBounds $period, TimeSeriesGrain $grain = TimeSeriesGrain::Month): ClosureDevelopmentSeries
    {
        $buckets = [];
        foreach ($minutes as $key => $closed) {
            $buckets[] = new ClosureTimeBucket($key, 0, $closed, $closed, 0, 1);
        }

        return ClosureDevelopmentSeries::create(
            $buckets,
            $this->criteria($period, $grain),
            new ClosureMonthCoverage([
                1 => ['2026-03', '2026-05', '2026-06', '2026-07'],
                2 => ['2026-03', '2026-04', '2026-05', '2026-06'],
            ]),
            new \DateTimeImmutable('2026-07-15 10:00:00'),
        );
    }

    private function criteria(StatisticsPeriodBounds $period, TimeSeriesGrain $grain): ClosureAnalyticsCriteria
    {
        return new ClosureAnalyticsCriteria(
            new StatisticsScopeCriteria([1, 2]),
            $period,
            $grain,
            new StatisticsFilter(StatisticsFilterScope::MyHospitals, null, null, StatisticsFilterPeriod::Year),
        );
    }
}
