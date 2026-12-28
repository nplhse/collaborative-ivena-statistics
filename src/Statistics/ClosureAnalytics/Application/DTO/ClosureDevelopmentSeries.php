<?php

declare(strict_types=1);

namespace App\Statistics\ClosureAnalytics\Application\DTO;

use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Application\TimeSeries\TimeSeriesAxisFiller;
use App\Statistics\Application\TimeSeries\TimeSeriesDataLevel;
use App\Statistics\Application\TimeSeries\TimeSeriesGrain;
use App\Statistics\ClosureAnalytics\Application\ClosureMonthCoverage;

/**
 * Closure duration per month or day, without the running month. The statistics overview and the overview of the closure
 * analytics show the same series.
 */
final readonly class ClosureDevelopmentSeries
{
    /**
     * @param list<string>   $labels        `YYYY-MM` or `YYYY-MM-DD`
     * @param list<int|null> $closedMinutes null for a point without closure data
     * @param list<string>   $levels        data level of each point
     */
    private function __construct(
        public array $labels,
        public array $closedMinutes,
        public array $levels,
    ) {
    }

    /**
     * A point without a closure has the value 0. A period with a start begins there, so months before the first import
     * show as missing; "all time" begins with the first import.
     *
     * @param list<ClosureTimeBucket> $buckets
     */
    public static function create(
        array $buckets,
        ClosureAnalyticsCriteria $criteria,
        ClosureMonthCoverage $coverage,
        \DateTimeImmutable $now,
    ): self {
        $firstMonth = $coverage->months()[0] ?? null;
        if (null === $firstMonth) {
            return new self([], [], []);
        }

        $minutes = [];
        foreach ($buckets as $bucket) {
            $minutes[$bucket->key] = $bucket->closedMinutes;
        }
        $start = $criteria->period->from ?? new \DateTimeImmutable($firstMonth.'-01 00:00:00');
        $minutes += [$start->format(TimeSeriesGrain::Day === $criteria->timeSeriesGrain ? 'Y-m-d' : 'Y-m') => 0];
        $points = TimeSeriesAxisFiller::fill(
            $criteria->timeSeriesGrain,
            new StatisticsPeriodBounds($start, $criteria->period->toExclusive ?? $now),
            $minutes,
            $now,
        );

        $labels = [];
        $closedMinutes = [];
        $levels = [];
        foreach ($points as $point) {
            $level = $coverage->level($point['key']);
            $labels[] = $point['key'];
            $closedMinutes[] = TimeSeriesDataLevel::Missing === $level ? null : $point['count'];
            $levels[] = $level->value;
        }

        return new self($labels, $closedMinutes, $levels);
    }

    public function pointsWithData(): int
    {
        return \count(array_filter($this->closedMinutes, \is_int(...)));
    }
}
