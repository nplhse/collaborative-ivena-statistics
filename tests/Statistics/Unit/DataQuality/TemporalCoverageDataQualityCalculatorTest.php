<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\DataQuality;

use App\Allocation\Application\DTO\MyHospitals\CoveredPeriod;
use App\Allocation\Application\DTO\MyHospitals\HospitalDataSnapshot;
use App\Allocation\Domain\Enum\SubmissionRhythm;
use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\DataQuality\DataQualityLevel;
use App\Statistics\DataQuality\TemporalCoverageDataQualityCalculator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The hospitals have 10,000 allocations unless a test says otherwise, so a gap of one day already counts.
 */
final class TemporalCoverageDataQualityCalculatorTest extends TestCase
{
    /**
     * @return iterable<string, array{list<array{string, string}>, int, DataQualityLevel}>
     */
    public static function deliveriesOf2025(): iterable
    {
        yield 'complete' => [[['2025-01-01', '2025-12-31']], 365, DataQualityLevel::High];
        yield 'July and August are missing' => [[['2025-01-01', '2025-06-30'], ['2025-09-01', '2025-12-31']], 303, DataQualityLevel::Medium];
        yield 'the second half is missing, later data exist' => [[['2025-01-01', '2025-06-30'], ['2026-01-01', '2026-06-30']], 181, DataQualityLevel::Low];
        yield 'an import with a single allocation in February covers one day' => [[['2025-01-01', '2025-01-31'], ['2025-02-10', '2025-02-10'], ['2025-03-01', '2025-12-31']], 338, DataQualityLevel::High];
        yield 'overlapping imports count once' => [[['2025-01-01', '2025-08-31'], ['2025-07-01', '2025-09-30']], 273, DataQualityLevel::Medium];
        yield 'joined in October' => [[['2025-10-01', '2025-12-31']], 92, DataQualityLevel::Low];
    }

    /**
     * @param list<array{string, string}> $imports
     */
    #[DataProvider('deliveriesOf2025')]
    public function testCoveredDaysOfAFinishedYear(array $imports, int $coveredDays, DataQualityLevel $level): void
    {
        $result = new TemporalCoverageDataQualityCalculator()->calculate([1 => $this->snapshot($imports)], $this->period('2025-01-01', '2026-01-01'), new \DateTimeImmutable('2026-12-06 09:00'));

        self::assertSame([$coveredDays, 365, $level], [$result->coveredDays, $result->dueDays, $result->level]);
    }

    public function testAnImportedMonthWithoutCasesIsCovered(): void
    {
        // One import for January to March, all 900 allocations are in January and March.
        $snapshot = $this->snapshot([['2025-01-01', '2025-03-31']], 900, ['2025-01' => 450, '2025-03' => 450]);

        $result = new TemporalCoverageDataQualityCalculator()->calculate([1 => $snapshot], $this->period('2025-02-01', '2025-03-01'), new \DateTimeImmutable('2026-12-06'));

        self::assertSame([28, 28], [$result->coveredDays, $result->dueDays]);
    }

    public function testAllocationsWithoutAnyKnownImportPeriodCoverNoDay(): void
    {
        $result = new TemporalCoverageDataQualityCalculator()->calculate([1 => $this->snapshot([], 300, ['2025-01' => 300])], $this->period('2025-01-01', '2025-02-01'), new \DateTimeImmutable('2026-12-06'));

        self::assertSame([0, 31, DataQualityLevel::Low], [$result->coveredDays, $result->dueDays, $result->level]);
    }

    public function testAShortGapOfASmallHospitalIsBridged(): void
    {
        // 59 allocations in 59 days: a gap of 4 days would hold 4 allocations, fewer than 5.
        $snapshot = $this->snapshot([['2025-01-01', '2025-01-27'], ['2025-02-01', '2025-02-28']], 59);

        $result = new TemporalCoverageDataQualityCalculator()->calculate([1 => $snapshot], $this->period('2025-01-01', '2025-03-01'), new \DateTimeImmutable('2026-12-06'));

        self::assertSame([59, 59], [$result->coveredDays, $result->dueDays]);
    }

    public function testOnlyDaysThatAreDueByTheRhythmCount(): void
    {
        // On 6 December 2026, monthly data are due up to 31 October (304 days) and quarterly data up to 30 June (181 days).
        $snapshots = [1 => $this->snapshot([['2026-01-01', '2026-10-31']]), 2 => $this->snapshot([['2026-01-01', '2026-06-30']])];
        $year = $this->period('2026-01-01', '2027-01-01');
        $now = new \DateTimeImmutable('2026-12-06 09:00');

        $quarterly = new TemporalCoverageDataQualityCalculator()->calculate($snapshots, $year, $now, [2 => SubmissionRhythm::Quarterly]);
        self::assertSame([485, 485], [$quarterly->coveredDays, $quarterly->dueDays]);

        $notChosen = new TemporalCoverageDataQualityCalculator()->calculate($snapshots, $year, $now);
        self::assertSame([485, 608], [$notChosen->coveredDays, $notChosen->dueDays]);
    }

    public function testAMonthThatIsNotDueYetIsNotApplicable(): void
    {
        $result = new TemporalCoverageDataQualityCalculator()->calculate([1 => $this->snapshot([['2026-11-01', '2026-11-20']])], $this->period('2026-11-01', '2026-12-01'), new \DateTimeImmutable('2026-12-06'));

        self::assertNull($result->level);
        self::assertSame(0, $result->dueDays);
    }

    public function testTheWholePeriodStartsWithTheFirstDataOfTheSelection(): void
    {
        // Due up to 31 October 2026. The first hospital delivers from 1 January (304 days), the second from 1 October (31 days).
        $result = new TemporalCoverageDataQualityCalculator()->calculate(
            [1 => $this->snapshot([['2026-01-01', '2026-10-31']]), 2 => $this->snapshot([['2026-10-01', '2026-10-31']])],
            new StatisticsPeriodBounds(null),
            new \DateTimeImmutable('2026-12-06'),
        );

        self::assertSame([335, 608, DataQualityLevel::Medium], [$result->coveredDays, $result->dueDays, $result->level]);
    }

    /**
     * @return iterable<string, array{string, DataQualityLevel}>
     */
    public static function limits(): iterable
    {
        // June 2025 has 30 days.
        yield '27 days are 90 %' => ['2025-06-27', DataQualityLevel::High];
        yield '26 days are below 90 %' => ['2025-06-26', DataQualityLevel::Medium];
        yield '15 days are 50 %' => ['2025-06-15', DataQualityLevel::Medium];
        yield '14 days are below 50 %' => ['2025-06-14', DataQualityLevel::Low];
    }

    #[DataProvider('limits')]
    public function testLimitsOfTheLevels(string $lastDay, DataQualityLevel $level): void
    {
        $result = new TemporalCoverageDataQualityCalculator()->calculate([1 => $this->snapshot([['2025-06-01', $lastDay]])], $this->period('2025-06-01', '2025-07-01'), new \DateTimeImmutable('2026-12-06'));

        self::assertSame($level, $result->level);
    }

    private function period(string $from, string $toExclusive): StatisticsPeriodBounds
    {
        return new StatisticsPeriodBounds(new \DateTimeImmutable($from), new \DateTimeImmutable($toExclusive));
    }

    /**
     * @param list<array{string, string}> $imports first and last day
     * @param array<string, int>          $volumes
     */
    private function snapshot(array $imports, int $allocations = 10000, array $volumes = []): HospitalDataSnapshot
    {
        $first = [] === $imports ? '2025-01-01' : $imports[0][0];
        $last = [] === $imports ? '2025-01-31' : $imports[\count($imports) - 1][1];

        return new HospitalDataSnapshot(
            1,
            $allocations,
            new \DateTimeImmutable($first),
            new \DateTimeImmutable($last),
            $volumes,
            array_map(static fn (array $import): CoveredPeriod => new CoveredPeriod(new \DateTimeImmutable($import[0]), new \DateTimeImmutable($import[1])), $imports),
            \count($imports),
            0,
            0,
            0,
            0,
            null,
            [],
            [],
        );
    }
}
