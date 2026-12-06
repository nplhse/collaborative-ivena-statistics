<?php

declare(strict_types=1);

namespace App\Tests\Engagement\Unit\Application;

use App\Engagement\Application\MonthlyReminderPeriodResolver;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class MonthlyReminderPeriodResolverTest extends TestCase
{
    public function testResolveUsesLastCompleteMonthForInsightsAndPreviousMonthForUpload(): void
    {
        $resolver = new MonthlyReminderPeriodResolver(new MockClock());
        $result = $resolver->resolve(new \DateTimeImmutable('2026-01-15 10:00:00', new \DateTimeZone('Europe/Berlin')));

        self::assertSame(2025, $result['reportingYear']);
        self::assertSame(11, $result['reportingMonth']);
        self::assertSame(2025, $result['uploadYear']);
        self::assertSame(12, $result['uploadMonth']);
        self::assertCount(12, $result['chartMonthKeys']);
        self::assertSame('2025-12', $result['chartMonthKeys'][11]);
        self::assertSame('2025-01', $result['chartMonthKeys'][0]);
    }

    public function testResolveOnFirstOfMonthSeparatesUploadAndInsightsByOneMonth(): void
    {
        $resolver = new MonthlyReminderPeriodResolver(new MockClock());
        $result = $resolver->resolve(new \DateTimeImmutable('2026-07-01 08:00:00', new \DateTimeZone('Europe/Berlin')));

        self::assertSame(2026, $result['reportingYear']);
        self::assertSame(5, $result['reportingMonth']);
        self::assertSame(2026, $result['uploadYear']);
        self::assertSame(6, $result['uploadMonth']);
    }

    /**
     * The reminder of 01.07.2026 asks for the June upload, so the window is July 2025 – June 2026 (#1936).
     */
    public function testTheTwelveMonthsEndWithTheUploadMonth(): void
    {
        $resolver = new MonthlyReminderPeriodResolver(new MockClock());

        $result = $resolver->resolve(new \DateTimeImmutable('2026-07-01 08:00:00', new \DateTimeZone('Europe/Berlin')));

        self::assertSame(
            ['2025-07', '2025-08', '2025-09', '2025-10', '2025-11', '2025-12', '2026-01', '2026-02', '2026-03', '2026-04', '2026-05', '2026-06'],
            $result['chartMonthKeys'],
        );
        self::assertSame('2025-07-01 00:00:00', $result['chartStart']->format('Y-m-d H:i:s'));
    }

    public function testResolveWithoutReferenceDateUsesTheBerlinDateOfTheClock(): void
    {
        // 23:30 UTC on 30 June is already 1 July in Berlin (CEST, UTC+2).
        $resolver = new MonthlyReminderPeriodResolver(new MockClock('2026-06-30 23:30:00', 'UTC'));
        $result = $resolver->resolve();

        self::assertSame(2026, $result['reportingYear']);
        self::assertSame(5, $result['reportingMonth']);
        self::assertSame(6, $result['uploadMonth']);
    }

    public function testTheReportingMonthOfADispatchIsTheMonthBeforeItsUploadMonth(): void
    {
        $resolver = new MonthlyReminderPeriodResolver(new MockClock());

        self::assertSame('2026-08', $resolver->reportingPeriodOfUploadPeriod('2026-09'));
        self::assertSame('2025-12', $resolver->reportingPeriodOfUploadPeriod('2026-01'), 'across the turn of the year');
        self::assertNull($resolver->reportingPeriodOfUploadPeriod('2026-13'));
        self::assertNull($resolver->reportingPeriodOfUploadPeriod('September'));
    }
}
