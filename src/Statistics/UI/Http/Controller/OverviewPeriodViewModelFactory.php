<?php

declare(strict_types=1);

namespace App\Statistics\UI\Http\Controller;

use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\StatisticsQueryKeys;
use Symfony\Component\HttpFoundation\Request;

/**
 * Selection of the period a statistics page shows.
 */
final readonly class OverviewPeriodViewModelFactory
{
    public function __construct(
        private PeriodSelectionViewModelFactory $periodSelection,
    ) {
    }

    public function create(Request $request, string $routeName, StatisticsFilter $filter): OverviewPeriodViewModel
    {
        return $this->periodSelection->create($request, $routeName, new PeriodQueryKeys(
            StatisticsQueryKeys::PERIOD,
            StatisticsQueryKeys::YEAR,
            StatisticsQueryKeys::MONTH,
            StatisticsQueryKeys::QUARTER,
            StatisticsQueryKeys::REMOVE_PERIOD_DEPENDENT,
            StatisticsQueryKeys::REMOVE_QUARTER_DEPENDENT,
            StatisticsQueryKeys::REMOVE_MONTH_DEPENDENT,
        ), $filter);
    }
}
