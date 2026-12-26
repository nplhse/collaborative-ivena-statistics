<?php

declare(strict_types=1);

namespace App\Statistics\Benchmarking\UI\Http\Controller;

use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\StatisticsQueryKeys;
use App\Statistics\UI\Http\Controller\OverviewPeriodViewModel;
use App\Statistics\UI\Http\Controller\PeriodQueryKeys;
use App\Statistics\UI\Http\Controller\PeriodSelectionViewModelFactory;
use Symfony\Component\HttpFoundation\Request;

/**
 * Selection of the period the benchmarking compares with.
 */
final readonly class BenchmarkComparisonPeriodViewModelFactory
{
    public function __construct(
        private PeriodSelectionViewModelFactory $periodSelection,
    ) {
    }

    public function create(Request $request, string $routeName, StatisticsFilter $filter): OverviewPeriodViewModel
    {
        return $this->periodSelection->create($request, $routeName, new PeriodQueryKeys(
            StatisticsQueryKeys::COMPARISON_PERIOD,
            StatisticsQueryKeys::COMPARISON_YEAR,
            StatisticsQueryKeys::COMPARISON_MONTH,
            StatisticsQueryKeys::COMPARISON_QUARTER,
            StatisticsQueryKeys::REMOVE_COMPARISON_PERIOD_DEPENDENT,
            StatisticsQueryKeys::REMOVE_COMPARISON_QUARTER_DEPENDENT,
            StatisticsQueryKeys::REMOVE_COMPARISON_MONTH_DEPENDENT,
        ), $filter);
    }
}
