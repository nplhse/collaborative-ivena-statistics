<?php

declare(strict_types=1);

namespace App\Statistics\ClosureAnalytics\Application;

use App\Statistics\Application\DTO\StatisticsDrawerFilter;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\DTO\StatisticsFilterScope;
use App\Statistics\Application\TimeSeries\TimeSeriesGrain;
use App\Statistics\ClosureAnalytics\Application\DTO\ClosureDevelopmentSeries;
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
        $development = ClosureDevelopmentSeries::create($this->cache->timeSeries($criteria), $criteria, $coverage, $this->clock->now());
        $byMonth = TimeSeriesGrain::Month === $criteria->timeSeriesGrain;

        return new ClosureOverviewSummary(
            $metrics->closureCount,
            $metrics->closedMinutes,
            $development,
            $byMonth ? \count($development->labels) : null,
            $byMonth ? $development->pointsWithData() : null,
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
}
