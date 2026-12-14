<?php

declare(strict_types=1);

namespace App\Statistics\Benchmarking\Application\Contract;

use App\Statistics\Application\DTO\StatisticsDrawerFilter;
use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\Statistics\Benchmarking\Infrastructure\Query\Dto\BenchmarkAggregationResult;

interface BenchmarkAggregationProviderInterface
{
    /**
     * A drawer filter applies to both sides alike (#1041). With $withHospitals the result also carries the hospitals
     * behind each cell of each side, for the small-cell rule (#1858); only restricted viewers need them.
     */
    public function aggregate(
        StatisticsScopeCriteria $primaryScope,
        StatisticsPeriodBounds $primaryPeriod,
        StatisticsScopeCriteria $comparisonScope,
        StatisticsPeriodBounds $comparisonPeriod,
        ?StatisticsDrawerFilter $drawerFilter = null,
        bool $withHospitals = false,
    ): BenchmarkAggregationResult;

    /**
     * Overview self-benchmark: reduced core counters + indication distribution only. A drawer filter applies to
     * both sides alike (monthly report, #1039).
     */
    public function aggregateForOverview(
        StatisticsScopeCriteria $primaryScope,
        StatisticsPeriodBounds $primaryPeriod,
        StatisticsScopeCriteria $comparisonScope,
        StatisticsPeriodBounds $comparisonPeriod,
        ?StatisticsDrawerFilter $drawerFilter = null,
        bool $withHospitals = false,
    ): BenchmarkAggregationResult;
}
