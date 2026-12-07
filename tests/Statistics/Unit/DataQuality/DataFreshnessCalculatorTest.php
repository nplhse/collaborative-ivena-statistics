<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\DataQuality;

use App\Allocation\Domain\Enum\SubmissionRhythm;
use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\DataQuality\DataFreshnessCalculator;
use PHPUnit\Framework\TestCase;

/**
 * #578: a finished period is checked against its last day, a period reaching today against the end of the month before
 * last. ADR 051: in a period reaching today, a hospital with a chosen rhythm is checked against the end of the quarter or
 * year before last instead.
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

    public function testAPeriodReachingTodayFollowsTheChosenRhythmOfEachHospital(): void
    {
        // On 6 December 2026 the period before last ends on 31 October (monthly), 30 June 2026 (quarterly) and
        // 31 December 2024 (yearly).
        $result = new DataFreshnessCalculator()->calculate(
            [
                1 => $this->day('2026-10-30'), // monthly, one day short
                2 => $this->day('2026-06-30'), // quarterly, exactly up to the end of Q2
                3 => $this->day('2026-06-29'), // quarterly, one day short
                4 => $this->day('2024-12-31'), // yearly, exactly up to the end of 2024
                5 => $this->day('2024-12-30'), // yearly, one day short
                6 => $this->day('2026-10-31'), // no chosen rhythm: monthly rule, up to date
            ],
            [1 => 'Monthly', 2 => 'Quarterly ok', 3 => 'Quarterly late', 4 => 'Yearly ok', 5 => 'Yearly late', 6 => 'Not chosen'],
            new StatisticsPeriodBounds(null),
            new \DateTimeImmutable('2026-12-06 09:00'),
            [1 => SubmissionRhythm::Monthly, 2 => SubmissionRhythm::Quarterly, 3 => SubmissionRhythm::Quarterly, 4 => SubmissionRhythm::Yearly, 5 => SubmissionRhythm::Yearly],
        );

        self::assertTrue($result->followsRhythms());
        self::assertEquals($this->day('2026-10-31'), $result->referenceDay);
        self::assertEquals(
            ['monthly' => $this->day('2026-10-31'), 'quarterly' => $this->day('2026-06-30'), 'yearly' => $this->day('2024-12-31')],
            $result->rhythmReferenceDays,
        );
        self::assertSame(6, $result->hospitalsWithData);
        self::assertSame(['Yearly late', 'Quarterly late', 'Monthly'], array_column($result->staleHospitals, 'name'));
        self::assertSame(['yearly', 'quarterly', 'monthly'], array_column($result->staleHospitals, 'rhythm'));
        self::assertEquals($this->day('2024-12-31'), $result->staleHospitals[0]['referenceDay']);
    }

    public function testAQuarterlyUploaderIsNotFlaggedBeforeItsNextUpload(): void
    {
        // On 2 January 2027 the fourth quarter may still be missing; data up to 30 September 2026 are enough, while the
        // monthly rule would ask for 30 November.
        $result = new DataFreshnessCalculator()->calculate(
            [1 => $this->day('2026-09-30'), 2 => $this->day('2026-09-29')],
            [1 => 'Nord', 2 => 'Süd'],
            new StatisticsPeriodBounds(new \DateTimeImmutable('2026-01-02')),
            new \DateTimeImmutable('2027-01-02 08:00'),
            [1 => SubmissionRhythm::Quarterly, 2 => SubmissionRhythm::Quarterly],
        );

        self::assertEquals($this->day('2026-09-30'), $result->rhythmReferenceDays['quarterly']);
        self::assertSame(['Süd'], array_column($result->staleHospitals, 'name'));
    }

    public function testAYearlyUploaderNeedsTheYearBeforeLastOnTheFirstDayOfAYear(): void
    {
        // On 1 January 2027 the year 2026 may still be missing; data must reach 31 December 2025.
        $result = new DataFreshnessCalculator()->calculate(
            [1 => $this->day('2025-12-31'), 2 => $this->day('2025-11-30')],
            [1 => 'Nord', 2 => 'Süd'],
            new StatisticsPeriodBounds(null),
            new \DateTimeImmutable('2027-01-01 00:00'),
            [1 => SubmissionRhythm::Yearly, 2 => SubmissionRhythm::Yearly],
        );

        self::assertEquals($this->day('2025-12-31'), $result->rhythmReferenceDays['yearly']);
        self::assertSame(['Süd'], array_column($result->staleHospitals, 'name'));
    }

    public function testTheQuarterBeforeLastOnTheLastDayOfAQuarter(): void
    {
        // On 31 March 2027 the running quarter is still Q1 2027; the quarter before last is Q3 2026.
        $result = new DataFreshnessCalculator()->calculate(
            [1 => $this->day('2026-09-30')],
            [1 => 'Nord'],
            new StatisticsPeriodBounds(null),
            new \DateTimeImmutable('2027-03-31 23:00'),
            [1 => SubmissionRhythm::Quarterly],
        );

        self::assertEquals($this->day('2026-09-30'), $result->rhythmReferenceDays['quarterly']);
        self::assertSame([], $result->staleHospitals);
    }

    public function testAFinishedPeriodNeedsDataUpToItsLastDayForEveryRhythm(): void
    {
        // June 2026, viewed on 6 December: every hospital needs data up to 30 June, whatever its rhythm.
        $june = new StatisticsPeriodBounds(new \DateTimeImmutable('2026-06-01'), new \DateTimeImmutable('2026-07-01'));

        $result = new DataFreshnessCalculator()->calculate(
            [1 => $this->day('2026-06-29'), 2 => $this->day('2026-06-29'), 3 => $this->day('2026-06-30')],
            [1 => 'Quarterly', 2 => 'Yearly', 3 => 'Monthly'],
            $june,
            new \DateTimeImmutable('2026-12-06 09:00'),
            [1 => SubmissionRhythm::Quarterly, 2 => SubmissionRhythm::Yearly, 3 => SubmissionRhythm::Monthly],
        );

        self::assertFalse($result->followsRhythms());
        self::assertEquals($this->day('2026-06-30'), $result->referenceDay);
        self::assertSame(['Quarterly', 'Yearly'], array_column($result->staleHospitals, 'name'));
    }

    public function testOnlyMonthlyHospitalsKeepTheSingleReferenceDay(): void
    {
        // A chosen monthly rhythm changes nothing: the drawer keeps naming one day.
        $result = new DataFreshnessCalculator()->calculate(
            [1 => $this->day('2026-10-31')],
            [1 => 'Nord'],
            new StatisticsPeriodBounds(null),
            new \DateTimeImmutable('2026-12-06 09:00'),
            [1 => SubmissionRhythm::Monthly],
        );

        self::assertFalse($result->followsRhythms());
        self::assertSame([], $result->rhythmReferenceDays);
    }

    private function day(string $day): \DateTimeImmutable
    {
        return new \DateTimeImmutable($day.' 00:00:00');
    }
}
