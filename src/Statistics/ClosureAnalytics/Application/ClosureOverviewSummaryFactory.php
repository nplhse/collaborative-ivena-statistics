<?php

declare(strict_types=1);

namespace App\Statistics\ClosureAnalytics\Application;

use App\Statistics\Application\DTO\StatisticsDrawerFilter;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\DTO\StatisticsFilterScope;
use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Application\TimeSeries\TimeSeriesAxisFiller;
use App\Statistics\Application\TimeSeries\TimeSeriesDataLevel;
use App\Statistics\Application\TimeSeries\TimeSeriesGrain;
use App\Statistics\ClosureAnalytics\Application\DTO\ClosureAnalyticsCriteria;
use App\Statistics\ClosureAnalytics\Application\DTO\ClosureOverviewSummary;
use App\Statistics\ClosureAnalytics\Infrastructure\Query\ClosureCoverageQuery;
use App\User\Domain\Entity\User;
use Psr\Clock\ClockInterface;

final readonly class ClosureOverviewSummaryFactory
{
    public function __construct(
        private ClosureAnalyticsHospitalScope $hospitalScope,
        private ClosureAnalyticsCriteriaFactory $criteriaFactory,
        private ClosureCoverageQuery $coverageQuery,
        private ClosureOverviewCache $cache,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Null when the selection cannot show closures ({@see self::supports()}), or when no closure import reaches into the period.
     */
    public function create(?User $user, StatisticsFilter $filter, StatisticsDrawerFilter $drawerFilter): ?ClosureOverviewSummary
    {
        if (!$this->supports($user, $filter, $drawerFilter)) {
            return null;
        }

        $criteria = $this->criteriaFactory->create($user, $filter);
        $coverage = $this->coverageQuery->closureMonths($criteria->scope->hospitalIds ?? []);
        if (!$coverage->reachesInto($criteria->period)) {
            return null;
        }

        $metrics = $this->cache->metrics($criteria);
        $labels = [];
        $closedMinutes = [];
        $levels = [];
        foreach ($this->axis($criteria, $coverage) as $point) {
            $level = $coverage->level($point['key']);
            $labels[] = $point['key'];
            $closedMinutes[] = TimeSeriesDataLevel::Missing === $level ? null : $point['count'];
            $levels[] = $level->value;
        }
        $byMonth = TimeSeriesGrain::Month === $criteria->timeSeriesGrain;

        return new ClosureOverviewSummary(
            $metrics->closureCount,
            $metrics->closedMinutes,
            $labels,
            $closedMinutes,
            $levels,
            $byMonth ? \count($labels) : null,
            $byMonth ? \count(array_filter($closedMinutes, \is_int(...))) : null,
        );
    }

    /**
     * Closures belong to the viewer's own hospitals. They have no patient, so the filter drawer cannot apply to them.
     */
    public function supports(?User $user, StatisticsFilter $filter, StatisticsDrawerFilter $drawerFilter): bool
    {
        return !$drawerFilter->isActive() && $this->isOwnScope($user, $filter);
    }

    /**
     * Closure Analytics falls back to all own hospitals in every other scope. The overview shows other figures there,
     * so it leaves the closures out instead.
     */
    private function isOwnScope(?User $user, StatisticsFilter $filter): bool
    {
        $allowed = $this->hospitalScope->allowedHospitalIds($user);

        return match ($filter->scope) {
            StatisticsFilterScope::MyHospitals => [] !== $allowed,
            StatisticsFilterScope::Hospital => \in_array($filter->hospitalId, $allowed, true),
            default => false,
        };
    }

    /**
     * The months or days of the period, with 0 for a point without a closure. A period with a start begins there, so
     * months before the first import show as missing; "all time" begins with the first import.
     *
     * @return list<array{key: string, count: int}>
     */
    private function axis(ClosureAnalyticsCriteria $criteria, ClosureMonthCoverage $coverage): array
    {
        $now = $this->clock->now();
        $minutes = [];
        foreach ($this->cache->timeSeries($criteria) as $bucket) {
            $minutes[$bucket->key] = $bucket->closedMinutes;
        }
        $start = $criteria->period->from ?? new \DateTimeImmutable($coverage->months()[0].'-01 00:00:00');
        $minutes += [$start->format(TimeSeriesGrain::Day === $criteria->timeSeriesGrain ? 'Y-m-d' : 'Y-m') => 0];

        return TimeSeriesAxisFiller::fill(
            $criteria->timeSeriesGrain,
            new StatisticsPeriodBounds($start, $criteria->period->toExclusive ?? $now),
            $minutes,
            $now,
        );
    }
}
