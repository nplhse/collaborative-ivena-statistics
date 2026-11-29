<?php

declare(strict_types=1);

namespace App\Statistics\Application\Contract;

use App\Statistics\Application\DTO\StatisticsDrawerFilter;
use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\Statistics\Application\Insights\InsightPopulationFilter;

/**
 * Cases per contributing hospital of one statistics result, the input of the comparison rule (#1857).
 */
interface CasesPerHospitalReaderInterface
{
    /**
     * @return array<int, int> hospital id => number of cases, only hospitals with cases
     */
    public function fetch(
        StatisticsScopeCriteria $scope,
        StatisticsPeriodBounds $period,
        ?StatisticsDrawerFilter $drawer = null,
        ?InsightPopulationFilter $population = null,
    ): array;
}
