<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\ClosureAnalytics\Application;

use App\Shared\Application\DataCoverage\CoverageGap;
use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\ClosureAnalytics\Application\DTO\ClosureImportCoverage;
use App\Statistics\ClosureAnalytics\Application\DTO\ClosureImportCoverageMonth;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureCoverage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(ClosureImportCoverage::class)]
final class ClosureImportCoverageTest extends TestCase
{
    public function testEachMonthUpToTheCurrentOneHasAState(): void
    {
        // January, 1 to 9 February, then nothing until 1 April; the last import ends on 30 April.
        $coverage = $this->coverage(['2026-01-01', '2026-02-10'], ['2026-04-01', '2026-05-01']);

        self::assertSame(
            ['2026-01 covered 31/31', '2026-02 partial 9/28', '2026-03 gap 0/31', '2026-04 covered 30/30', '2026-05 not-delivered 0/31', '2026-06 in-progress 0/30'],
            $this->months($coverage, '2026-06-15 12:00'),
        );
    }

    public function testTheCurrentMonthIsNeverCovered(): void
    {
        self::assertSame(
            ['2026-01 covered 31/31', '2026-02 in-progress 28/28'],
            $this->months($this->coverage(['2026-01-01', '2026-03-01']), '2026-02-28 23:00'),
        );
    }

    public function testImportsWithoutAPeriodHaveNoMonths(): void
    {
        self::assertSame([], $this->months(new ClosureImportCoverage(ClosureImportCoverage::CLOSURES, 1, 1, ClosureCoverage::fromRanges([])), '2026-02-01'));
    }

    /**
     * @return iterable<string, array{string, string, string, int}>
     */
    public static function gaps(): iterable
    {
        yield 'change to winter time (#3248)' => ['2025-10-01', '2026-01-01', '01.10.2025 – 31.12.2025', 92];
        yield 'change to summer time' => ['2026-03-01', '2026-04-01', '01.03.2026 – 31.03.2026', 31];
        yield 'one day inside a month' => ['2026-04-10', '2026-04-11', '10.04.2026 – 10.04.2026', 1];
    }

    #[DataProvider('gaps')]
    public function testAGapCountsItsCalendarDays(string $from, string $to, string $period, int $days): void
    {
        $gaps = $this->coverage(['2025-01-01', $from], [$to, '2027-01-01'])->gaps();

        self::assertSame(
            [[$period, $days]],
            array_map(static fn (CoverageGap $gap): array => [$gap->firstDay->format('d.m.Y').' – '.$gap->lastDay->format('d.m.Y'), $gap->days], $gaps),
        );
    }

    /**
     * Covered in January and from 11 April on, so the gap lasts from 1 February to 10 April. The period begins in March.
     */
    public function testAPeriodLimitsMonthsAndGaps(): void
    {
        $coverage = $this->coverage(['2026-01-01', '2026-02-01'], ['2026-04-11', '2026-06-01']);
        $period = new StatisticsPeriodBounds(new \DateTimeImmutable('2026-03-01'), new \DateTimeImmutable('2026-05-01'));

        self::assertSame(
            ['2026-03 gap 0/31', '2026-04 partial 20/30'],
            $this->months($coverage, '2026-07-15', $period),
        );
        self::assertSame(
            ['2026-03-01 2026-04-10 41'],
            array_map(static fn (CoverageGap $gap): string => $gap->firstDay->format('Y-m-d').' '.$gap->lastDay->format('Y-m-d').' '.$gap->days, $coverage->gaps($period)),
        );
    }

    /**
     * @param array{string, string} ...$ranges
     */
    private function coverage(array ...$ranges): ClosureImportCoverage
    {
        return new ClosureImportCoverage(ClosureImportCoverage::ALLOCATIONS, \count($ranges), 0, ClosureCoverage::fromRanges(array_values(array_map(
            static fn (array $range): array => [new \DateTimeImmutable($range[0]), new \DateTimeImmutable($range[1])],
            $ranges,
        ))));
    }

    /**
     * @return list<string>
     */
    private function months(ClosureImportCoverage $coverage, string $now, ?StatisticsPeriodBounds $period = null): array
    {
        return array_map(
            static fn (ClosureImportCoverageMonth $month): string => \sprintf('%s %s %d/%d', $month->month->format('Y-m'), $month->state->value, $month->coveredDays, $month->days),
            $coverage->months(new \DateTimeImmutable($now), $period),
        );
    }
}
