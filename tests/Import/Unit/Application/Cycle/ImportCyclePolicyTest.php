<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Application\Cycle;

use App\Allocation\Domain\Enum\SubmissionRhythm;
use App\Import\Application\Cycle\ImportCycleAssessment;
use App\Import\Application\Cycle\ImportCyclePolicy;
use App\Import\Application\Cycle\ImportCycleStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * #770 with the default settings: cycle = median gap (at least 7 days), delayed after 1.5 cycles (rounded down),
 * late after 3 cycles (at least 30 days), judged from 4 imports on. A chosen rhythm (#2101, ADR 051) has fixed
 * deadlines in days since the last import: monthly 45/90, quarterly 120/182, yearly 425/545.
 */
final class ImportCyclePolicyTest extends TestCase
{
    public function testAMonthlyUploaderIsDelayedAfterOneAndAHalfCycles(): void
    {
        // Gaps 31, 31, 30 days: median 31, delayed after 46 days (1.5 × 31, rounded down), overdue after 3 × 31 = 93 days.
        $imports = $this->dates('2026-07-01', '2026-08-01', '2026-09-01', '2026-10-01');

        $delayed = new ImportCyclePolicy()->assess(5, $imports, new \DateTimeImmutable('2026-11-29 12:00'));

        self::assertInstanceOf(ImportCycleAssessment::class, $delayed);
        self::assertSame(31, $delayed->expectedCycleDays);
        self::assertSame(46, $delayed->delayedAfterDays);
        self::assertSame(93, $delayed->overdueAfterDays);
        self::assertSame(59, $delayed->daysSinceLastImport);
        self::assertSame(ImportCycleStatus::Delayed, $delayed->status());
        self::assertFalse($delayed->isOverdue());
    }

    public function testAMonthlyUploaderIsOverdueAfterThreeMonths(): void
    {
        $imports = $this->dates('2026-07-01', '2026-08-01', '2026-09-01', '2026-10-01');

        $late = new ImportCyclePolicy()->assess(5, $imports, new \DateTimeImmutable('2027-01-03 12:00'));

        // 1 October to 3 January: 31 + 30 + 31 + 2 = 94 days.
        self::assertInstanceOf(ImportCycleAssessment::class, $late);
        self::assertSame(94, $late->daysSinceLastImport);
        self::assertSame(ImportCycleStatus::Late, $late->status());
        self::assertTrue($late->isOverdue());
    }

    /**
     * @return iterable<string, array{string, ImportCycleStatus}>
     */
    public static function monthlyBoundaries(): iterable
    {
        // Last import 1 October, cycle 31: on track up to 46 days (1.5 × 31 = 46.5), delayed up to 93, then late.
        yield '46 days' => ['2026-11-16 12:00', ImportCycleStatus::OnTrack];
        yield '47 days' => ['2026-11-17 12:00', ImportCycleStatus::Delayed];
        yield '93 days' => ['2027-01-02 12:00', ImportCycleStatus::Delayed];
        yield '94 days' => ['2027-01-03 12:00', ImportCycleStatus::Late];
    }

    #[DataProvider('monthlyBoundaries')]
    public function testAMonthlyUploaderMovesThroughTheStatuses(string $now, ImportCycleStatus $expected): void
    {
        $imports = $this->dates('2026-07-01', '2026-08-01', '2026-09-01', '2026-10-01');

        $assessment = new ImportCyclePolicy()->assess(5, $imports, new \DateTimeImmutable($now));

        self::assertSame($expected, $assessment?->status());
    }

    /**
     * @return iterable<string, array{string, ImportCycleStatus}>
     */
    public static function weeklyBoundaries(): iterable
    {
        // Last import 22 October, cycle 7: on track up to 10 days (1.5 × 7 = 10.5), delayed up to the 30-day minimum.
        yield '10 days' => ['2026-11-01 12:00', ImportCycleStatus::OnTrack];
        yield '11 days' => ['2026-11-02 12:00', ImportCycleStatus::Delayed];
        yield '30 days' => ['2026-11-21 12:00', ImportCycleStatus::Delayed];
        yield '31 days' => ['2026-11-22 12:00', ImportCycleStatus::Late];
    }

    #[DataProvider('weeklyBoundaries')]
    public function testAWeeklyUploaderMovesThroughTheStatuses(string $now, ImportCycleStatus $expected): void
    {
        $imports = $this->dates('2026-10-01', '2026-10-08', '2026-10-15', '2026-10-22');

        $assessment = new ImportCyclePolicy()->assess(7, $imports, new \DateTimeImmutable($now));

        self::assertSame($expected, $assessment?->status());
    }

    public function testAnIrregularUploaderGetsTheMedianNotTheMean(): void
    {
        // Gaps 2, 1, 27, 3 days: median (2 + 3) / 2 = 2.5, rounded to 3, raised to the 7-day floor; the one long
        // pause does not stretch the cycle. Overdue after max(3 × 7, 30) = 30 days.
        $imports = $this->dates('2026-10-01', '2026-10-03', '2026-10-04', '2026-10-31', '2026-11-03');

        $assessment = new ImportCyclePolicy()->assess(6, $imports, new \DateTimeImmutable('2026-12-04 12:00'));

        self::assertInstanceOf(ImportCycleAssessment::class, $assessment);
        self::assertSame(7, $assessment->expectedCycleDays);
        self::assertSame(30, $assessment->overdueAfterDays);
        self::assertSame(31, $assessment->daysSinceLastImport);
        self::assertTrue($assessment->isOverdue());
    }

    public function testThirtyDaysAreNeverOverdue(): void
    {
        // Weekly uploads: cycle 7, 3 × 7 = 21 days is raised to the 30-day minimum.
        $imports = $this->dates('2026-10-01', '2026-10-08', '2026-10-15', '2026-10-22');

        $assessment = new ImportCyclePolicy()->assess(7, $imports, new \DateTimeImmutable('2026-11-21 12:00'));

        self::assertInstanceOf(ImportCycleAssessment::class, $assessment);
        self::assertSame(30, $assessment->daysSinceLastImport);
        self::assertFalse($assessment->isOverdue());
    }

    public function testARareUploaderIsNotJudged(): void
    {
        $imports = $this->dates('2026-01-01', '2026-05-01', '2026-09-01');

        $assessment = new ImportCyclePolicy()->assess(8, $imports, new \DateTimeImmutable('2026-11-29'));

        self::assertNull($assessment);
    }

    public function testTheSettingsChangeTheThresholds(): void
    {
        // Factor 2, delay 1.2, floor 10, minimum 15, judged from 3 imports: gaps 4 and 6 → median 5 → floor 10 →
        // delayed after 12, overdue after 20.
        $policy = new ImportCyclePolicy(factor: 2, delayFactor: 1.2, floorDays: 10, minimumDays: 15, minimumImports: 3);

        $assessment = $policy->assess(9, $this->dates('2026-11-01', '2026-11-05', '2026-11-11'), new \DateTimeImmutable('2026-12-02 12:00'));

        self::assertInstanceOf(ImportCycleAssessment::class, $assessment);
        self::assertSame(10, $assessment->expectedCycleDays);
        self::assertSame(12, $assessment->delayedAfterDays);
        self::assertSame(20, $assessment->overdueAfterDays);
        self::assertSame(21, $assessment->daysSinceLastImport);
        self::assertTrue($assessment->isOverdue());
    }

    /**
     * Last import at 09:00, checked at 12:00 of the given day; the day count is the number of whole days between.
     *
     * @return iterable<string, array{SubmissionRhythm, string, string, int, ImportCycleStatus}>
     */
    public static function chosenRhythmBoundaries(): iterable
    {
        // Monthly, last import 1 October 2026: 31 days of October + 14 = 45 on 15 November, 90 on 30 December.
        yield 'monthly, 45 days' => [SubmissionRhythm::Monthly, '2026-10-01', '2026-11-15', 45, ImportCycleStatus::OnTrack];
        yield 'monthly, 46 days' => [SubmissionRhythm::Monthly, '2026-10-01', '2026-11-16', 46, ImportCycleStatus::Delayed];
        yield 'monthly, 90 days' => [SubmissionRhythm::Monthly, '2026-10-01', '2026-12-30', 90, ImportCycleStatus::Delayed];
        yield 'monthly, 91 days' => [SubmissionRhythm::Monthly, '2026-10-01', '2026-12-31', 91, ImportCycleStatus::Late];
        // Quarterly, last import 15 January 2026: 31 + 28 + 31 + 30 = 120 on 15 May, 182 on 16 July.
        yield 'quarterly, 120 days' => [SubmissionRhythm::Quarterly, '2026-01-15', '2026-05-15', 120, ImportCycleStatus::OnTrack];
        yield 'quarterly, 121 days' => [SubmissionRhythm::Quarterly, '2026-01-15', '2026-05-16', 121, ImportCycleStatus::Delayed];
        yield 'quarterly, 182 days' => [SubmissionRhythm::Quarterly, '2026-01-15', '2026-07-16', 182, ImportCycleStatus::Delayed];
        yield 'quarterly, 183 days' => [SubmissionRhythm::Quarterly, '2026-01-15', '2026-07-17', 183, ImportCycleStatus::Late];
        // Yearly, last import 10 January 2025: 365 on 10 January 2026, + 31 + 28 + 1 = 425 on 11 March 2026,
        // + 180 (to 9 July) = 545.
        yield 'yearly, 425 days' => [SubmissionRhythm::Yearly, '2025-01-10', '2026-03-11', 425, ImportCycleStatus::OnTrack];
        yield 'yearly, 426 days' => [SubmissionRhythm::Yearly, '2025-01-10', '2026-03-12', 426, ImportCycleStatus::Delayed];
        yield 'yearly, 545 days' => [SubmissionRhythm::Yearly, '2025-01-10', '2026-07-09', 545, ImportCycleStatus::Delayed];
        yield 'yearly, 546 days' => [SubmissionRhythm::Yearly, '2025-01-10', '2026-07-10', 546, ImportCycleStatus::Late];
    }

    #[DataProvider('chosenRhythmBoundaries')]
    public function testAChosenRhythmHasFixedDeadlines(SubmissionRhythm $rhythm, string $lastImport, string $now, int $days, ImportCycleStatus $expected): void
    {
        $assessment = new ImportCyclePolicy()->assessChosen(3, $rhythm, new \DateTimeImmutable($lastImport.' 09:00'), new \DateTimeImmutable($now.' 12:00'), null);

        self::assertSame($days, $assessment->daysSinceLastImport);
        self::assertSame($expected, $assessment->status());
        self::assertSame($rhythm, $assessment->chosenRhythm);
    }

    public function testAChosenRhythmNamesItsExpectedCycleAndKeepsTheObservedOne(): void
    {
        $assessment = new ImportCyclePolicy()->assessChosen(3, SubmissionRhythm::Quarterly, new \DateTimeImmutable('2026-10-01 09:00'), new \DateTimeImmutable('2026-10-02 12:00'), 31);

        self::assertSame([91, 120, 182, 31], [$assessment->expectedCycleDays, $assessment->delayedAfterDays, $assessment->overdueAfterDays, $assessment->observedCycleDays]);
    }

    public function testTheRhythmDeadlinesComeFromTheSettings(): void
    {
        $policy = new ImportCyclePolicy(rhythmDeadlines: ['yearly' => ['expected_days' => 360, 'delayed_after_days' => 400, 'overdue_after_days' => 500]]);

        $assessment = $policy->assessChosen(3, SubmissionRhythm::Yearly, new \DateTimeImmutable('2025-01-10 09:00'), new \DateTimeImmutable('2026-05-26 12:00'), null);

        // 10 January 2025 to 26 May 2026: 365 + 31 + 28 + 31 + 30 + 16 = 501 days, more than 500.
        self::assertSame(501, $assessment->daysSinceLastImport);
        self::assertSame(ImportCycleStatus::Late, $assessment->status());
    }

    public function testTheObservedCycleIsTheRoundedMedianGap(): void
    {
        $policy = new ImportCyclePolicy();

        self::assertSame(31, $policy->observedCycleDays($this->dates('2026-07-01', '2026-08-01', '2026-09-01', '2026-10-01')));
        self::assertNull($policy->observedCycleDays($this->dates('2026-07-01', '2026-08-01', '2026-09-01')));
    }

    /**
     * @return non-empty-list<\DateTimeImmutable>
     */
    private function dates(string $first, string ...$more): array
    {
        return [
            new \DateTimeImmutable($first.' 09:00'),
            ...array_map(static fn (string $day): \DateTimeImmutable => new \DateTimeImmutable($day.' 09:00'), array_values($more)),
        ];
    }
}
