<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\DataQuality;

use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\DataQuality\DataFreshnessCalculator;
use PHPUnit\Framework\TestCase;

/**
 * #578: a finished period is checked against its last day, a period reaching today against the end of the month before
 * last.
 */
final class DataFreshnessCalculatorTest extends TestCase
{
    public function testAFinishedPeriodNeedsDataUpToItsLastDay(): void
    {
        // June 2026, viewed on 29 November: the last day is 30 June.
        $june = new StatisticsPeriodBounds(new \DateTimeImmutable('2026-06-01'), new \DateTimeImmutable('2026-07-01'));

        $result = new DataFreshnessCalculator()->calculate(
            [1 => $this->day('2026-06-30'), 2 => $this->day('2026-06-15'), 3 => $this->day('2026-07-10'), 4 => $this->day('2026-06-29')],
            [1 => 'Nord', 2 => 'Süd', 3 => 'Ost', 4 => 'West'],
            $june,
            new \DateTimeImmutable('2026-11-29 12:00'),
        );

        self::assertFalse($result->runningPeriod);
        self::assertEquals($this->day('2026-06-30'), $result->referenceDay);
        self::assertSame(4, $result->hospitalsWithData);
        // Oldest data first.
        self::assertSame(['Süd', 'West'], array_column($result->staleHospitals, 'name'));
        self::assertEquals($this->day('2026-06-15'), $result->staleHospitals[0]['lastDay']);
    }

    public function testAPeriodReachingTodayNeedsDataUpToTheEndOfTheMonthBeforeLast(): void
    {
        // Last 12 months on 29 November: October may still be missing, September may not; reference day 30 September.
        $last12Months = new StatisticsPeriodBounds(new \DateTimeImmutable('2025-11-29'));

        $result = new DataFreshnessCalculator()->calculate(
            [1 => $this->day('2026-09-30'), 2 => $this->day('2026-09-29'), 3 => $this->day('2026-11-20')],
            [1 => 'Nord', 3 => 'Ost'],
            $last12Months,
            new \DateTimeImmutable('2026-11-29 12:00'),
        );

        self::assertTrue($result->runningPeriod);
        self::assertEquals($this->day('2026-09-30'), $result->referenceDay);
        // A hospital without a name is listed by its id.
        self::assertSame(['#2'], array_column($result->staleHospitals, 'name'));
    }

    public function testAMonthlyUploaderIsNotFlaggedBeforeItsNextUpload(): void
    {
        // On 3 December the November upload may still be due; data up to 31 October are enough.
        $allTime = new StatisticsPeriodBounds(null);

        $result = new DataFreshnessCalculator()->calculate([1 => $this->day('2026-10-31'), 2 => $this->day('2026-10-30')], [1 => 'Nord', 2 => 'Süd'], $allTime, new \DateTimeImmutable('2026-12-03 08:00'));

        self::assertEquals($this->day('2026-10-31'), $result->referenceDay);
        self::assertSame(['Süd'], array_column($result->staleHospitals, 'name'));
    }

    public function testTheEndOfFebruaryFollowsTheCalendar(): void
    {
        // On 15 April the month before last is February 2027, which ends on the 28th.
        $result = new DataFreshnessCalculator()->calculate([1 => $this->day('2027-02-28')], [1 => 'Nord'], new StatisticsPeriodBounds(null), new \DateTimeImmutable('2027-04-15 08:00'));

        self::assertEquals($this->day('2027-02-28'), $result->referenceDay);
        self::assertSame([], $result->staleHospitals);
    }

    public function testTheCurrentMonthCountsAsRunning(): void
    {
        $november = new StatisticsPeriodBounds(new \DateTimeImmutable('2026-11-01'), new \DateTimeImmutable('2026-12-01'));

        $result = new DataFreshnessCalculator()->calculate([1 => $this->day('2026-11-05')], [1 => 'Nord'], $november, new \DateTimeImmutable('2026-11-29 12:00'));

        self::assertTrue($result->runningPeriod);
        self::assertSame([], $result->staleHospitals);
    }

    public function testAPeriodEndingTodayIsFinished(): void
    {
        // October ends at 1 November 00:00; on 1 November it is over and needs data up to 31 October.
        $october = new StatisticsPeriodBounds(new \DateTimeImmutable('2026-10-01'), new \DateTimeImmutable('2026-11-01'));

        $result = new DataFreshnessCalculator()->calculate([1 => $this->day('2026-10-30')], [1 => 'Nord'], $october, new \DateTimeImmutable('2026-11-01 08:00'));

        self::assertFalse($result->runningPeriod);
        self::assertEquals($this->day('2026-10-31'), $result->referenceDay);
        self::assertSame(['Nord'], array_column($result->staleHospitals, 'name'));
    }

    private function day(string $day): \DateTimeImmutable
    {
        return new \DateTimeImmutable($day.' 00:00:00');
    }
}
