<?php

declare(strict_types=1);

namespace App\Statistics\ClosureAnalytics\Application\Timeline;

use App\Statistics\Application\DTO\StatisticsFilterPeriod;

/**
 * Views of the closure timeline, from the month table of the selected period to one day.
 */
enum ClosureTimelineLevel: string
{
    case Months = 'months';
    case Year = 'year';
    case Quarter = 'quarter';
    case Month = 'month';
    case Week = 'week';
    case Day = 'day';

    /**
     * The views a selected period offers. The first one is the start.
     *
     * @return non-empty-list<self>
     */
    public static function forPeriod(StatisticsFilterPeriod $period): array
    {
        return match ($period) {
            StatisticsFilterPeriod::Month => [self::Month, self::Week, self::Day],
            StatisticsFilterPeriod::Quarter => [self::Months, self::Quarter, self::Month, self::Week, self::Day],
            StatisticsFilterPeriod::Year,
            StatisticsFilterPeriod::Last12Months,
            StatisticsFilterPeriod::AllTime => self::cases(),
        };
    }

    /**
     * Start of the calendar unit that contains the date.
     */
    public function start(\DateTimeImmutable $date): \DateTimeImmutable
    {
        $year = (int) $date->format('Y');
        $month = (int) $date->format('n');

        $start = match ($this) {
            self::Year => $date->setDate($year, 1, 1),
            self::Quarter => $date->setDate($year, $month - ($month - 1) % 3, 1),
            self::Month => $date->setDate($year, $month, 1),
            self::Week => $date->modify('monday this week'),
            self::Day => $date,
            self::Months => throw new \LogicException('The month table has no calendar unit.'),
        };

        return $start->setTime(0, 0);
    }

    /**
     * Exclusive end of the calendar unit that contains the date.
     */
    public function end(\DateTimeImmutable $date): \DateTimeImmutable
    {
        return $this->start($date)->modify(match ($this) {
            self::Year => '+1 year',
            self::Quarter => '+3 months',
            self::Month => '+1 month',
            self::Week => '+1 week',
            self::Day => '+1 day',
            self::Months => throw new \LogicException('The month table has no calendar unit.'),
        });
    }

    /**
     * Single closures can only be told apart from the week on, so the colour shows their type there.
     */
    public function showsEventTypes(): bool
    {
        return self::Week === $this || self::Day === $this;
    }
}
