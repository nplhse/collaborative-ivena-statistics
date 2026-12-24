<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\AnalysisExplorer\Application;

use App\Statistics\AnalysisExplorer\Application\ExplorerChronologicalAxis;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDimensionGrain;
use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ExplorerChronologicalAxisTest extends TestCase
{
    /**
     * @param non-empty-list<string> $observed
     * @param list<string>           $expected
     */
    #[DataProvider('provideAxes')]
    public function testTheAxisHasEveryPeriodOfTheSelection(AnalysisDimensionGrain $grain, ?string $from, ?string $toExclusive, array $observed, string $now, array $expected): void
    {
        $bounds = new StatisticsPeriodBounds(
            null === $from ? null : new \DateTimeImmutable($from),
            null === $toExclusive ? null : new \DateTimeImmutable($toExclusive),
        );

        self::assertSame($expected, ExplorerChronologicalAxis::keys($grain, $bounds, $observed, new \DateTimeImmutable($now)));
    }

    public function testASeasonalAxisFollowsTheYear(): void
    {
        $now = new \DateTimeImmutable('2025-02-10');
        $winter = new StatisticsPeriodBounds(new \DateTimeImmutable('2024-12-01'), new \DateTimeImmutable('2025-03-01'));

        self::assertSame(['1', '2', '12'], ExplorerChronologicalAxis::seasonalKeys(AnalysisDimensionGrain::Month, $winter, ['12'], $now));
        self::assertSame(['1', '2', '3', '4'], ExplorerChronologicalAxis::seasonalKeys(AnalysisDimensionGrain::Quarter, new StatisticsPeriodBounds(null), ['3'], $now));
        self::assertCount(52, ExplorerChronologicalAxis::seasonalKeys(AnalysisDimensionGrain::Week, new StatisticsPeriodBounds(null), ['7'], $now));
        self::assertCount(53, ExplorerChronologicalAxis::seasonalKeys(AnalysisDimensionGrain::Week, new StatisticsPeriodBounds(null), ['53'], $now));
    }

    /**
     * @return iterable<string, array{AnalysisDimensionGrain, ?string, ?string, list<string>, string, list<string>}>
     */
    public static function provideAxes(): iterable
    {
        yield 'open selection over two years, up to the running month' => [AnalysisDimensionGrain::CalendarMonth, null, null, ['202412', '202411'], '2025-02-10', ['202411', '202412', '202501', '202502']];
        yield 'a closed quarter starts within the year' => [AnalysisDimensionGrain::CalendarMonth, '2024-04-01', '2024-07-01', ['202405'], '2025-02-10', ['202404', '202405', '202406']];
        yield 'quarters' => [AnalysisDimensionGrain::CalendarQuarter, null, null, ['20243'], '2025-01-01', ['20243', '20244', '20251']];
        yield 'years' => [AnalysisDimensionGrain::Year, null, null, ['2022'], '2024-05-01', ['2022', '2023', '2024']];
        // 2024-12-30 is the Monday of week 1 of 2025.
        yield 'weeks around New Year' => [AnalysisDimensionGrain::CalendarWeek, '2024-12-01', '2025-01-01', ['202449'], '2025-02-10', ['202448', '202449', '202450', '202451', '202452', '202501']];
        // 2020 has a week 53, which ends on 2021-01-03.
        yield 'week 53' => [AnalysisDimensionGrain::CalendarWeek, null, null, ['202052'], '2021-01-05', ['202052', '202053', '202101']];
        yield 'days up to today' => [AnalysisDimensionGrain::Day, '2024-05-01', '2024-06-01', ['2024-05-01'], '2024-05-03 08:00', ['2024-05-01', '2024-05-02', '2024-05-03']];
    }
}
