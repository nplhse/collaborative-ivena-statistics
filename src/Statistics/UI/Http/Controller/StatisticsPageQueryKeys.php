<?php

declare(strict_types=1);

namespace App\Statistics\UI\Http\Controller;

use App\Statistics\Application\StatisticsQueryKeys;

/**
 * Query keys the scope and period menus of a statistics page write to: the primary filter of the statistics
 * pages or the comparison filter of the benchmark page.
 */
final readonly class StatisticsPageQueryKeys
{
    /**
     * @param list<string> $removeScopeDependent
     * @param list<string> $removePeriodDependent
     * @param list<string> $removeMonthDependent
     */
    private function __construct(
        public string $scope,
        public string $hospital,
        public string $period,
        public string $year,
        public string $month,
        public string $quarter,
        public array $removeScopeDependent,
        public array $removePeriodDependent,
        public array $removeMonthDependent,
    ) {
    }

    public static function primary(): self
    {
        return new self(
            StatisticsQueryKeys::SCOPE,
            StatisticsQueryKeys::HOSPITAL,
            StatisticsQueryKeys::PERIOD,
            StatisticsQueryKeys::YEAR,
            StatisticsQueryKeys::MONTH,
            StatisticsQueryKeys::QUARTER,
            StatisticsQueryKeys::REMOVE_SCOPE_DEPENDENT,
            StatisticsQueryKeys::REMOVE_PERIOD_DEPENDENT,
            StatisticsQueryKeys::REMOVE_MONTH_DEPENDENT,
        );
    }

    public static function comparison(): self
    {
        return new self(
            StatisticsQueryKeys::COMPARISON_SCOPE,
            StatisticsQueryKeys::COMPARISON_HOSPITAL,
            StatisticsQueryKeys::COMPARISON_PERIOD,
            StatisticsQueryKeys::COMPARISON_YEAR,
            StatisticsQueryKeys::COMPARISON_MONTH,
            StatisticsQueryKeys::COMPARISON_QUARTER,
            StatisticsQueryKeys::REMOVE_COMPARISON_SCOPE_DEPENDENT,
            StatisticsQueryKeys::REMOVE_COMPARISON_PERIOD_DEPENDENT,
            StatisticsQueryKeys::REMOVE_COMPARISON_MONTH_DEPENDENT,
        );
    }
}
