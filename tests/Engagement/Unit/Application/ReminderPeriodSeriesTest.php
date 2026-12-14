<?php

declare(strict_types=1);

namespace App\Tests\Engagement\Unit\Application;

use App\Allocation\Domain\Enum\SubmissionRhythm;
use App\Engagement\Application\ReminderPeriodResolver;
use App\Engagement\Application\ReminderPeriodSeries;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * #2101, R5: trend chart and import history per rhythm, for reminders sent on 1 July 2026 (monthly, quarterly) and
 * 4 January 2027 (yearly).
 */
final class ReminderPeriodSeriesTest extends TestCase
{
    /**
     * The reminder of 1 July 2026 asks for June: twelve months July 2025 – June 2026 for chart and history (#1936).
     */
    public function testAMonthlyReminderShowsTwelveMonthsUpToTheUploadMonth(): void
    {
        $period = $this->period(SubmissionRhythm::Monthly, '2026-07-01');
        $months = ['2025-07', '2025-08', '2025-09', '2025-10', '2025-11', '2025-12', '2026-01', '2026-02', '2026-03', '2026-04', '2026-05', '2026-06'];

        self::assertSame(['start' => '2025-07-01', 'keys' => $months, 'unit' => 'month'], $this->plain(ReminderPeriodSeries::chart($period)));
        self::assertSame(['start' => '2025-07-01', 'keys' => $months, 'unit' => 'month'], $this->plain(ReminderPeriodSeries::importHistory($period)));
        self::assertSame(['2026-04-01', '2025-05-01'], [ReminderPeriodSeries::previousReportingStart($period)->format('Y-m-d'), ReminderPeriodSeries::yearAgoReportingStart($period)?->format('Y-m-d')]);
    }

    /**
     * The quarterly reminder of 1 July 2026 asks for Q2 2026 and shows Q1 2026: eight quarters Q3 2024 – Q2 2026 in
     * the chart, four quarters Q3 2025 – Q2 2026 in the history, compared with Q4 2025 and Q1 2025.
     */
    public function testAQuarterlyReminderShowsEightAndFourQuarters(): void
    {
        $period = $this->period(SubmissionRhythm::Quarterly, '2026-07-01');

        self::assertSame(
            ['start' => '2024-07-01', 'keys' => ['2024-Q3', '2024-Q4', '2025-Q1', '2025-Q2', '2025-Q3', '2025-Q4', '2026-Q1', '2026-Q2'], 'unit' => 'quarter'],
            $this->plain(ReminderPeriodSeries::chart($period)),
        );
        self::assertSame(
            ['start' => '2025-07-01', 'keys' => ['2025-Q3', '2025-Q4', '2026-Q1', '2026-Q2'], 'unit' => 'quarter'],
            $this->plain(ReminderPeriodSeries::importHistory($period)),
        );
        self::assertSame(['2025-10-01', '2025-01-01'], [ReminderPeriodSeries::previousReportingStart($period)->format('Y-m-d'), ReminderPeriodSeries::yearAgoReportingStart($period)?->format('Y-m-d')]);
    }

    /**
     * The yearly reminder of 4 January 2027 asks for 2026 and shows 2025: the twelve months of 2025 in the chart,
     * the years 2024 – 2026 in the history, compared with 2024; no separate year-ago comparison.
     */
    public function testAYearlyReminderShowsTheMonthsOfTheReportingYearAndThreeYears(): void
    {
        $period = $this->period(SubmissionRhythm::Yearly, '2027-01-04');

        self::assertSame(
            ['start' => '2025-01-01', 'keys' => ['2025-01', '2025-02', '2025-03', '2025-04', '2025-05', '2025-06', '2025-07', '2025-08', '2025-09', '2025-10', '2025-11', '2025-12'], 'unit' => 'month'],
            $this->plain(ReminderPeriodSeries::chart($period)),
        );
        self::assertSame(['start' => '2024-01-01', 'keys' => ['2024', '2025', '2026'], 'unit' => 'year'], $this->plain(ReminderPeriodSeries::importHistory($period)));
        self::assertSame(['2024-01-01', null], [ReminderPeriodSeries::previousReportingStart($period)->format('Y-m-d'), ReminderPeriodSeries::yearAgoReportingStart($period)]);
    }

    public function testMonthlyCountsAreSummedIntoQuartersAndYears(): void
    {
        $counts = ['2025-12' => 4, '2026-01' => 10, '2026-02' => 20, '2026-03' => 30, '2026-04' => 5];

        self::assertSame(['2025-Q4' => 4, '2026-Q1' => 60, '2026-Q2' => 5], ReminderPeriodSeries::sumByPeriod('quarter', $counts));
        self::assertSame(['2025' => 4, '2026' => 65], ReminderPeriodSeries::sumByPeriod('year', $counts));
        self::assertSame($counts, ReminderPeriodSeries::sumByPeriod('month', $counts));
    }

    /**
     * A quarter counts as imported when any of its months had a successful import; failed beats missing.
     */
    public function testMonthlyStatusesAreFoldedIntoPeriods(): void
    {
        $statuses = [
            '2025-07' => 'missing', '2025-08' => 'missing', '2025-09' => 'missing',
            '2025-10' => 'failed', '2025-11' => 'missing', '2025-12' => 'missing',
            '2026-01' => 'failed', '2026-02' => 'success', '2026-03' => 'failed',
            '2026-04' => 'success', '2026-05' => 'success', '2026-06' => 'success',
        ];

        self::assertSame(
            ['2025-Q3' => 'missing', '2025-Q4' => 'failed', '2026-Q1' => 'success', '2026-Q2' => 'success'],
            ReminderPeriodSeries::foldStatuses('quarter', ['2025-Q3', '2025-Q4', '2026-Q1', '2026-Q2'], $statuses),
        );
        self::assertSame(['2025' => 'failed', '2026' => 'success'], ReminderPeriodSeries::foldStatuses('year', ['2025', '2026'], $statuses));
    }

    public function testMonthKeysEndBeforeTheEnd(): void
    {
        self::assertSame(
            ['2025-11', '2025-12', '2026-01'],
            ReminderPeriodSeries::monthKeys(new \DateTimeImmutable('2025-11-01'), new \DateTimeImmutable('2026-02-01')),
        );
    }

    private function period(SubmissionRhythm $rhythm, string $date): \App\Engagement\Application\Dto\ReminderPeriod
    {
        return new ReminderPeriodResolver(new MockClock())->forRhythm($rhythm, new \DateTimeImmutable($date.' 08:00', new \DateTimeZone('Europe/Berlin')));
    }

    /**
     * @param array{start: \DateTimeImmutable, keys: list<string>, unit: string} $series
     *
     * @return array{start: string, keys: list<string>, unit: string}
     */
    private function plain(array $series): array
    {
        return ['start' => $series['start']->format('Y-m-d'), 'keys' => $series['keys'], 'unit' => $series['unit']];
    }
}
