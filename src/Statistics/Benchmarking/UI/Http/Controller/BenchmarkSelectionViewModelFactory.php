<?php

declare(strict_types=1);

namespace App\Statistics\Benchmarking\UI\Http\Controller;

use App\Statistics\Application\DTO\StatisticsFilter;
use App\User\Domain\Entity\User;
use Symfony\Component\HttpFoundation\Request;

final readonly class BenchmarkSelectionViewModelFactory
{
    public function __construct(
        private BenchmarkComparisonPageViewModelFactory $benchmarkComparisonPageViewModelFactory,
        private BenchmarkComparisonPeriodViewModelFactory $benchmarkComparisonPeriodViewModelFactory,
    ) {
    }

    public function create(
        Request $request,
        ?User $user,
        StatisticsFilter $comparisonFilter,
    ): BenchmarkSelectionViewModel {
        $routeName = 'app_stats_benchmarking';

        return new BenchmarkSelectionViewModel(
            $this->benchmarkComparisonPageViewModelFactory->create($request, $routeName, $user, $comparisonFilter),
            $this->benchmarkComparisonPeriodViewModelFactory->create($request, $routeName, $comparisonFilter),
        );
    }
}
