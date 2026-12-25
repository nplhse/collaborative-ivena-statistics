<?php

declare(strict_types=1);

namespace App\Statistics\ClosedDepartmentAssignments\Application\DTO;

use App\Statistics\Application\DTO\StatisticsDrawerFilter;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\Statistics\Application\TimeSeries\TimeSeriesGrain;

final readonly class ClosedDepartmentAssignmentsCriteria
{
    public function __construct(
        public StatisticsScopeCriteria $scope,
        public StatisticsPeriodBounds $period,
        public TimeSeriesGrain $timeSeriesGrain,
        public StatisticsFilter $filter,
        public bool $canExplore,
        public ?StatisticsDrawerFilter $drawerFilter = null,
    ) {
    }

    public function withPeriod(StatisticsPeriodBounds $period): self
    {
        return new self($this->scope, $period, $this->timeSeriesGrain, $this->filter, $this->canExplore, $this->drawerFilter);
    }
}
