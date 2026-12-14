<?php

declare(strict_types=1);

namespace App\Statistics\Application\SummarizedReport;

use App\Statistics\Application\DTO\StatisticsDrawerFilter;
use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;

/**
 * Scope, period and drawer a report counts over; the input of the comparison rule for that report (#1857).
 */
final readonly class ReportPopulation
{
    public function __construct(
        public StatisticsScopeCriteria $scope,
        public StatisticsPeriodBounds $period,
        public ?StatisticsDrawerFilter $drawer = null,
    ) {
    }
}
