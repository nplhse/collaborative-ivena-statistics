<?php

declare(strict_types=1);

namespace App\Statistics\ClosureAnalytics\Application;

use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Application\TimeSeries\TimeSeriesDataLevel;

/**
 * The calendar months the closure imports of each hospital reach into (#3199).
 *
 * IVENA files carry no export period. The first and the last closure of a file stand in for it, so a day-by-day check
 * would find a gap in almost every month. A month therefore has data as soon as one import reaches into it.
 */
final readonly class ClosureMonthCoverage
{
    /**
     * @param array<int, non-empty-list<string>> $monthsByHospital hospital id => months as `YYYY-MM`
     */
    public function __construct(private array $monthsByHospital)
    {
    }

    public function reachesInto(StatisticsPeriodBounds $period): bool
    {
        foreach ($this->months() as $month) {
            $start = new \DateTimeImmutable($month.'-01 00:00:00');
            if ((!$period->from instanceof \DateTimeImmutable || $start->modify('+1 month') > $period->from)
                && (!$period->toExclusive instanceof \DateTimeImmutable || $start < $period->toExclusive)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    public function months(): array
    {
        $months = array_values(array_unique(array_merge(...array_values($this->monthsByHospital))));
        sort($months, \SORT_STRING);

        return $months;
    }

    /**
     * A hospital takes part in a month between its first and its last month with data, as in
     * {@see \App\Statistics\Application\TimeSeries\TimeSeriesDataLevelMap}.
     *
     * @param string $key `YYYY-MM` or `YYYY-MM-DD`
     */
    public function level(string $key): TimeSeriesDataLevel
    {
        $month = substr($key, 0, 7);
        $delivered = 0;
        $lacking = 0;
        foreach ($this->monthsByHospital as $months) {
            if (\in_array($month, $months, true)) {
                ++$delivered;
            } elseif ($month > min($months) && $month < max($months)) {
                ++$lacking;
            }
        }

        return match (true) {
            0 === $delivered => TimeSeriesDataLevel::Missing,
            $lacking > 0 => TimeSeriesDataLevel::Partial,
            default => TimeSeriesDataLevel::Complete,
        };
    }
}
