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
     * @param ?string $requiredColumn projection column that must be set (lists that only count cases with a joined
     *                                entity, e.g. `infection_id`); lowercase snake case
     *
     * @return array<int, int> hospital id => number of cases, only hospitals with cases
     */
    public function fetch(
        StatisticsScopeCriteria $scope,
        StatisticsPeriodBounds $period,
        ?StatisticsDrawerFilter $drawer = null,
        ?InsightPopulationFilter $population = null,
        ?string $requiredColumn = null,
    ): array;

    /**
     * Cases per hospital in the scope and in all assignments, with the same period, drawer, population and required
     * column, read in one statement so that both counts rest on the same projection state (ADR 058).
     *
     * @return array<int, array{scope: int, all: int}> hospital id => cases, only hospitals with cases in all assignments
     */
    public function fetchWithAllAssignments(
        StatisticsScopeCriteria $scope,
        StatisticsPeriodBounds $period,
        ?StatisticsDrawerFilter $drawer = null,
        ?InsightPopulationFilter $population = null,
        ?string $requiredColumn = null,
    ): array;
}
