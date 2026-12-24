<?php

declare(strict_types=1);

namespace App\Statistics\Application\TimeSeries;

use App\Statistics\Application\DTO\StatisticsFilterPeriod;

/**
 * Maps a selected filter period to the automatic time-series bucket size.
 *
 * Period remains the query window; this grain is only the chart/table aggregation.
 */
final class TimeSeriesGrainResolver
{
    public static function resolve(StatisticsFilterPeriod $period): TimeSeriesGrain
    {
        return match ($period) {
            StatisticsFilterPeriod::Month => TimeSeriesGrain::Day,
            StatisticsFilterPeriod::Year,
            StatisticsFilterPeriod::Quarter,
            StatisticsFilterPeriod::Last12Months,
            StatisticsFilterPeriod::AllTime => TimeSeriesGrain::Month,
        };
    }

    /**
     * Refines an explicit time-axis grain when it would collapse to a single period-sized bucket.
     *
     * Finer grains (e.g. week within a year) are left unchanged. Open periods (`last_12_months`, `all`)
     * never clamp, so views such as allocations-by-year keep yearly buckets.
     */
    public static function clampGrainValue(StatisticsFilterPeriod $period, string $grain): string
    {
        return match ($period) {
            StatisticsFilterPeriod::Month => match ($grain) {
                'month', 'calendar_month', 'quarter', 'calendar_quarter', 'year' => TimeSeriesGrain::Day->value,
                default => $grain,
            },
            StatisticsFilterPeriod::Quarter => match ($grain) {
                'quarter' => 'month',
                'calendar_quarter', 'year' => 'calendar_month',
                default => $grain,
            },
            StatisticsFilterPeriod::Year => 'year' === $grain ? 'calendar_month' : $grain,
            StatisticsFilterPeriod::Last12Months,
            StatisticsFilterPeriod::AllTime => $grain,
        };
    }
}
