<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Application\Cycle;

use App\Import\Application\Cycle\ImportCycleAssessment;
use App\Import\Application\Cycle\ImportCyclePolicy;
use App\Import\Application\Cycle\ImportCycleStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * #770 with the default settings: cycle = median gap (at least 7 days), delayed after 1.5 cycles (rounded down),
 * late after 3 cycles (at least 30 days), judged from 4 imports on.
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
