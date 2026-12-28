<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\ClosureAnalytics\Application\Timeline;

use App\Statistics\Application\DTO\StatisticsFilterPeriod;
use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\ClosureAnalytics\Application\Timeline\ClosureTimelineHeaderCell;
use App\Statistics\ClosureAnalytics\Application\Timeline\ClosureTimelineLevel;
use App\Statistics\ClosureAnalytics\Application\Timeline\ClosureTimelineView;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeClock;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(ClosureTimelineView::class)]
#[CoversClass(ClosureTimelineLevel::class)]
final class ClosureTimelineViewTest extends TestCase
{
    /**
     * The selected period is 15 November 2025 to 31 October 2026.
     *
     * @return iterable<string, array{ClosureTimelineLevel, string, string, string}>
     */
    public static function windows(): iterable
    {
        yield 'year, cut at the start of the period' => [ClosureTimelineLevel::Year, '2025-12-01', '2025-11-15', '2026-01-01'];
        yield 'quarter' => [ClosureTimelineLevel::Quarter, '2026-06-30', '2026-04-01', '2026-07-01'];
        yield 'quarter, cut at the end of the period' => [ClosureTimelineLevel::Quarter, '2026-10-05', '2026-10-01', '2026-11-01'];
        yield 'week over the turn of a month' => [ClosureTimelineLevel::Week, '2026-04-01', '2026-03-30', '2026-04-06'];
        yield 'day' => [ClosureTimelineLevel::Day, '2026-04-01', '2026-04-01', '2026-04-02'];
    }

    #[DataProvider('windows')]
    public function testAViewIsLimitedToTheSelectedPeriod(ClosureTimelineLevel $level, string $date, string $from, string $to): void
    {
        $view = $this->view(StatisticsFilterPeriod::Last12Months, '2025-11-15', '2026-11-01', $level, $date);

        self::assertSame($level, $view->level);
        self::assertSame([$from, $to], [$view->bounds->from?->format('Y-m-d'), $view->bounds->toExclusive?->format('Y-m-d')]);
    }

    public function testADateOutsideTheSelectedPeriodLeadsToTheStart(): void
    {
        $view = $this->view(StatisticsFilterPeriod::Year, '2026-01-01', '2027-01-01', ClosureTimelineLevel::Month, '2027-01-05');

        self::assertSame(ClosureTimelineLevel::Months, $view->level);
        self::assertSame('2026-01-01', $view->bounds->from?->format('Y-m-d'));
    }

    /**
     * The week from 30 March to 5 April was opened from April, so the path leads back to April.
     */
    public function testThePathLeadsBackOverTheMonthOfTheDate(): void
    {
        $view = $this->view(StatisticsFilterPeriod::AllTime, null, null, ClosureTimelineLevel::Week, '2026-04-01');

        self::assertSame(['months', 'year', 'quarter', 'month', 'week'], array_map(static fn (ClosureTimelineLevel $level): string => $level->value, $view->path));
        self::assertSame('2026-04-01', $view->date?->format('Y-m-d'));
    }

    public function testASelectedMonthStartsInTheMonthView(): void
    {
        $view = $this->view(StatisticsFilterPeriod::Month, '2026-05-01', '2026-06-01', ClosureTimelineLevel::Year, '2026-01-01');

        self::assertSame(ClosureTimelineLevel::Month, $view->level);
        self::assertSame('2026-05-01', $view->date?->format('Y-m-d'));
    }

    /**
     * November 2026 begins on a Sunday, so week 44 has one of the 30 days.
     */
    public function testHeadersOfAMonthAreWeeksAndDays(): void
    {
        [$weeks, $days] = $this->view(StatisticsFilterPeriod::AllTime, null, null, ClosureTimelineLevel::Month, '2026-11-01')->headers();

        self::assertSame(
            ['01. 3.3', '02. 23.3', '09. 23.3', '16. 23.3', '23. 23.3', '30. 3.3'],
            array_map(static fn (ClosureTimelineHeaderCell $cell): string => \sprintf('%s %.1f', $cell->startsAt->format('d.'), $cell->width), $weeks),
        );
        self::assertCount(30, $days);
    }

    /**
     * On 29 March 2026 the clocks skip the hour from 2 to 3, so the day has 23 hours.
     */
    public function testHoursOfAShortDayKeepTheirRealWidth(): void
    {
        [$hours] = $this->view(StatisticsFilterPeriod::AllTime, null, null, ClosureTimelineLevel::Day, '2026-03-29')->headers();

        self::assertCount(12, $hours);
        self::assertEqualsWithDelta(100 / 23, $hours[1]->width, 0.001);
        self::assertEqualsWithDelta(200 / 23, $hours[2]->width, 0.001);
        self::assertEqualsWithDelta(100, $hours[11]->left + $hours[11]->width, 0.001);
    }

    private function view(StatisticsFilterPeriod $period, ?string $from, ?string $to, ClosureTimelineLevel $level, string $date): ClosureTimelineView
    {
        return ClosureTimelineView::create(
            $period,
            new StatisticsPeriodBounds(
                null === $from ? null : new \DateTimeImmutable($from),
                null === $to ? null : new \DateTimeImmutable($to),
            ),
            $level,
            new \DateTimeImmutable($date, ClosureVolumeClock::zone()),
        );
    }
}
