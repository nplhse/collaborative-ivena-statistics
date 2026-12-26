<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\ClosureAnalytics\Application\Timeline;

use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\ClosureAnalytics\Application\Timeline\ClosureTimelineMonthTable;
use App\Statistics\ClosureAnalytics\Application\Timeline\ClosureTimelineTotal;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ClosureTimelineMonthTable::class)]
final class ClosureTimelineMonthTableTest extends TestCase
{
    /**
     * Today is 15 February 2026, so the last 12 months begin in March 2025. Only June has closures.
     */
    public function testTheLastTwelveMonthsIncludeMonthsWithoutClosuresAndTheRunningMonth(): void
    {
        $table = $this->table(['2025-06' => new ClosureTimelineTotal(60, 1)], '2025-03-01', null);

        self::assertSame([2025 => range(3, 12), 2026 => [1, 2]], array_map(array_keys(...), $table->years));
        self::assertSame(1, $table->years[2025][6]->total->eventCount);
        self::assertSame(0, $table->years[2025][7]->total->eventCount);
        self::assertFalse($table->years[2026][1]->running);
        self::assertTrue($table->years[2026][2]->running);
    }

    public function testTheWholePeriodBeginsWithTheFirstClosure(): void
    {
        $table = $this->table(['2025-11' => new ClosureTimelineTotal(60, 1)], null, null);

        self::assertSame([2025 => [11, 12], 2026 => [1, 2]], array_map(array_keys(...), $table->years));
    }

    public function testAQuarterHasThreeMonths(): void
    {
        $table = $this->table(['2025-11' => new ClosureTimelineTotal(60, 1)], '2025-10-01', '2026-01-01');

        self::assertSame([2025 => [10, 11, 12]], array_map(array_keys(...), $table->years));
        self::assertFalse($table->hasRunningMonth());
    }

    /**
     * @param array<string, ClosureTimelineTotal> $months
     */
    private function table(array $months, ?string $from, ?string $to): ClosureTimelineMonthTable
    {
        return ClosureTimelineMonthTable::create(
            $months,
            [],
            new StatisticsPeriodBounds(
                null === $from ? null : new \DateTimeImmutable($from),
                null === $to ? null : new \DateTimeImmutable($to),
            ),
            new \DateTimeImmutable('2026-02-15 12:00'),
        );
    }
}
