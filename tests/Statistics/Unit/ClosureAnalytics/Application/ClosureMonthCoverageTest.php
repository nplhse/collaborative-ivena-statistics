<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\ClosureAnalytics\Application;

use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Application\TimeSeries\TimeSeriesDataLevel;
use App\Statistics\ClosureAnalytics\Application\ClosureMonthCoverage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Hospital 1 delivered January, March and April 2026, hospital 2 February to April and hospital 3 only June.
 */
final class ClosureMonthCoverageTest extends TestCase
{
    /**
     * @return iterable<string, array{string, TimeSeriesDataLevel}>
     */
    public static function points(): iterable
    {
        yield 'before the first import' => ['2025-12', TimeSeriesDataLevel::Missing];
        yield 'hospital 2 has not joined yet' => ['2026-01', TimeSeriesDataLevel::Complete];
        yield 'hospital 1 lacks the month' => ['2026-02', TimeSeriesDataLevel::Partial];
        yield 'both hospitals delivered' => ['2026-03', TimeSeriesDataLevel::Complete];
        yield 'nobody delivered' => ['2026-05', TimeSeriesDataLevel::Missing];
        yield 'a day takes the level of its month' => ['2026-02-17', TimeSeriesDataLevel::Partial];
    }

    #[DataProvider('points')]
    public function testLevelOfAPoint(string $key, TimeSeriesDataLevel $expected): void
    {
        self::assertSame($expected, $this->coverage()->level($key));
    }

    /**
     * @return iterable<string, array{?string, ?string, bool}>
     */
    public static function periods(): iterable
    {
        yield 'all time' => [null, null, true];
        yield 'open end in the last month' => ['2026-06-15', null, true];
        yield 'open end after the last month' => ['2026-07-01', null, false];
        yield 'only the month without data' => ['2026-05-01', '2026-06-01', false];
        yield 'ends before the first month' => ['2025-01-01', '2026-01-01', false];
    }

    #[DataProvider('periods')]
    public function testWhetherImportsReachIntoAPeriod(?string $from, ?string $toExclusive, bool $expected): void
    {
        $period = new StatisticsPeriodBounds(
            null === $from ? null : new \DateTimeImmutable($from),
            null === $toExclusive ? null : new \DateTimeImmutable($toExclusive),
        );

        self::assertSame($expected, $this->coverage()->reachesInto($period));
    }

    public function testNoImportReachesIntoNoPeriod(): void
    {
        self::assertFalse(new ClosureMonthCoverage([])->reachesInto(new StatisticsPeriodBounds(null)));
    }

    private function coverage(): ClosureMonthCoverage
    {
        return new ClosureMonthCoverage([
            1 => ['2026-01', '2026-03', '2026-04'],
            2 => ['2026-02', '2026-03', '2026-04'],
            3 => ['2026-06'],
        ]);
    }
}
