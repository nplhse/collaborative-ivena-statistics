<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\ClosureAnalytics\Application\Volume;

use App\Statistics\ClosureAnalytics\Application\Volume\ClosureCoverage;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeProvisionalReason;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeReferenceWindow;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(ClosureCoverage::class)]
final class ClosureCoverageTest extends TestCase
{
    #[Test]
    public function mergesTouchingRangesAndReportsGaps(): void
    {
        $coverage = ClosureCoverage::fromRanges([
            [new \DateTimeImmutable('2026-02-01'), new \DateTimeImmutable('2026-03-01')],
            [new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-02-01')],
            [new \DateTimeImmutable('2026-04-01'), new \DateTimeImmutable('2026-05-01')],
        ]);

        self::assertCount(2, $coverage->ranges());
        self::assertSame('2026-03-01', $coverage->gaps()[0][0]->format('Y-m-d'));
        self::assertSame('2026-04-01', $coverage->gaps()[0][1]->format('Y-m-d'));
        self::assertTrue($coverage->covers(new \DateTimeImmutable('2026-01-15'), new \DateTimeImmutable('2026-02-20')));
        self::assertFalse($coverage->covers(new \DateTimeImmutable('2026-02-15'), new \DateTimeImmutable('2026-04-02')));
        self::assertSame('2026-03-01', $coverage->coveredUntil(new \DateTimeImmutable('2026-01-10 12:00'))?->format('Y-m-d'));
        self::assertNull($coverage->coveredUntil(new \DateTimeImmutable('2026-03-10')));
    }

    #[Test]
    public function coveredDaysContainOnlyFullyCoveredDaysInsideTheWindow(): void
    {
        $coverage = ClosureCoverage::fromRanges([
            [new \DateTimeImmutable('2026-03-02 12:00'), new \DateTimeImmutable('2026-03-05 00:00')],
        ]);

        $days = $coverage->coveredDays(new \DateTimeImmutable('2026-03-01'), new \DateTimeImmutable('2026-03-10'));

        self::assertSame(['2026-03-03', '2026-03-04'], array_keys($days));
        self::assertSame(
            ['2026-03-04'],
            array_keys($coverage->coveredDays(new \DateTimeImmutable('2026-03-04'), new \DateTimeImmutable('2026-03-10'))),
        );
    }

    #[Test]
    public function daylightSavingDaysCountAsCalendarDays(): void
    {
        $coverage = ClosureCoverage::fromRanges([
            [new \DateTimeImmutable('2026-03-28'), new \DateTimeImmutable('2026-03-31')],
            [new \DateTimeImmutable('2026-10-24'), new \DateTimeImmutable('2026-10-27')],
        ]);

        self::assertArrayHasKey('2026-03-29', $coverage->coveredDays(new \DateTimeImmutable('2026-03-28'), new \DateTimeImmutable('2026-03-31')));
        self::assertArrayHasKey('2026-10-25', $coverage->coveredDays(new \DateTimeImmutable('2026-10-24'), new \DateTimeImmutable('2026-10-27')));
    }

    #[Test]
    public function emptyCoverageCoversNothing(): void
    {
        $coverage = ClosureCoverage::fromRanges([]);

        self::assertTrue($coverage->isEmpty());
        self::assertSame([], $coverage->coveredDays(new \DateTimeImmutable('2026-03-01'), new \DateTimeImmutable('2026-03-10')));
    }

    #[Test]
    public function quietDaysAtAMonthBoundaryBetweenTwoImportsCountAsCovered(): void
    {
        // October ends with its last closure on 29.10 (period until 30.10), November starts on 01.11:
        // the 2-day gap 30.10–01.11 contains the month start and is bridged (#1019).
        $coverage = ClosureCoverage::fromRanges([
            [new \DateTimeImmutable('2025-10-01'), new \DateTimeImmutable('2025-10-30')],
            [new \DateTimeImmutable('2025-11-01'), new \DateTimeImmutable('2025-12-01')],
        ]);

        self::assertCount(1, $coverage->ranges());
        self::assertSame([], $coverage->gaps());
        self::assertTrue($coverage->covers(new \DateTimeImmutable('2025-10-15'), new \DateTimeImmutable('2025-11-15')));
    }

    #[Test]
    public function aGapOfExactlyThreeDaysAtTheMonthStartIsBridged(): void
    {
        // 29.10 00:00 to 01.11 00:00 = 3 days; the month start is the gap's end.
        $coverage = ClosureCoverage::fromRanges([
            [new \DateTimeImmutable('2025-10-01'), new \DateTimeImmutable('2025-10-29')],
            [new \DateTimeImmutable('2025-11-01'), new \DateTimeImmutable('2025-12-01')],
        ]);

        self::assertSame([], $coverage->gaps());
    }

    #[Test]
    public function aGapStartingOnTheMonthStartIsBridged(): void
    {
        // December until 01.01, January from 02.01: the one-day gap is New Year's Day.
        $coverage = ClosureCoverage::fromRanges([
            [new \DateTimeImmutable('2025-12-01'), new \DateTimeImmutable('2026-01-01')],
            [new \DateTimeImmutable('2026-01-02'), new \DateTimeImmutable('2026-02-01')],
        ]);

        self::assertSame([], $coverage->gaps());
    }

    #[Test]
    public function aGapLongerThanThreeDaysAtTheMonthBoundaryStaysAGap(): void
    {
        // 29.07 to 02.08 = 4 days.
        $coverage = ClosureCoverage::fromRanges([
            [new \DateTimeImmutable('2026-07-01'), new \DateTimeImmutable('2026-07-29')],
            [new \DateTimeImmutable('2026-08-02'), new \DateTimeImmutable('2026-09-01')],
        ]);

        self::assertCount(1, $coverage->gaps());
        self::assertSame('2026-07-29', $coverage->gaps()[0][0]->format('Y-m-d'));
        self::assertSame('2026-08-02', $coverage->gaps()[0][1]->format('Y-m-d'));
    }

    #[Test]
    public function aShortGapInsideAMonthStaysAGap(): void
    {
        // 10.03 to 12.03 is short but contains no month start.
        $coverage = ClosureCoverage::fromRanges([
            [new \DateTimeImmutable('2026-03-01'), new \DateTimeImmutable('2026-03-10')],
            [new \DateTimeImmutable('2026-03-12'), new \DateTimeImmutable('2026-04-01')],
        ]);

        self::assertCount(1, $coverage->gaps());
    }

    #[Test]
    public function theOpenEndAfterTheLastImportStaysUncovered(): void
    {
        // Nothing after 30.10: the quiet 30.10–31.10 is not bridged without a following import.
        $coverage = ClosureCoverage::fromRanges([
            [new \DateTimeImmutable('2025-10-01'), new \DateTimeImmutable('2025-10-30')],
        ]);

        self::assertFalse($coverage->covers(new \DateTimeImmutable('2025-10-15'), new \DateTimeImmutable('2025-11-01')));
    }

    #[Test]
    public function anEventBeforeQuietMonthEdgesBecomesFinalOnceTheNextMonthIsImported(): void
    {
        // Event ends 10.10.2025 12:00; the 4 reference weeks after it run until 07.11.2025 12:00.
        // Allocations cover October and November; the October closure export ends 30.10 (quiet 30.–31.10).
        $eventEnd = new \DateTimeImmutable('2025-10-10 12:00');
        $window = new ClosureVolumeReferenceWindow(4, 4);
        $allocations = ClosureCoverage::fromRanges([[new \DateTimeImmutable('2025-10-01'), new \DateTimeImmutable('2025-12-01')]]);
        $october = [new \DateTimeImmutable('2025-10-01'), new \DateTimeImmutable('2025-10-30')];
        $november = [new \DateTimeImmutable('2025-11-01'), new \DateTimeImmutable('2025-12-01')];

        self::assertSame(
            ClosureVolumeProvisionalReason::AwaitingClosures,
            ClosureVolumeProvisionalReason::forEvent($eventEnd, $window, $allocations, ClosureCoverage::fromRanges([$october])),
        );
        self::assertNull(ClosureVolumeProvisionalReason::forEvent($eventEnd, $window, $allocations, ClosureCoverage::fromRanges([$october, $november])));
    }
}
