<?php

declare(strict_types=1);

namespace App\Statistics\Application\Overview;

use App\Statistics\Application\CellSuppression\CellSuppressionViewer;
use App\Statistics\Application\ComparisonPrivacyGate;
use App\Statistics\Application\DTO\StatisticsContext;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\Statistics\Application\Overview\Dto\OverviewSelfBenchmarkFrameViewModel;
use App\Statistics\Application\StatisticsScopeResolver;
use App\Statistics\UI\Http\Navigation\StatisticsNavigationUrlBuilder;
use Symfony\Component\HttpFoundation\Request;

final readonly class OverviewSelfBenchmarkFrameFactory
{
    public function __construct(
        private OverviewComparisonPeriodResolver $comparisonPeriodResolver,
        private OverviewExecutiveKpiFactory $executiveKpiFactory,
        private OverviewSelfBenchmarkFactory $selfBenchmarkFactory,
        private OverviewHospitalInsightsProvider $hospitalInsightsProvider,
        private StatisticsNavigationUrlBuilder $navigationUrlBuilder,
        private StatisticsScopeResolver $scopeResolver,
        private ComparisonPrivacyGate $comparisonPrivacyGate,
        private OverviewComparisonCoverage $comparisonCoverage,
        private CellSuppressionViewer $viewer,
    ) {
    }

    public function build(
        Request $request,
        StatisticsContext $context,
        string $reportingPeriodLabel,
    ): OverviewSelfBenchmarkFrameViewModel {
        $comparison = $this->comparisonPeriodResolver->resolve($context->filter);
        $scope = $this->scopeResolver->resolveCriteria($context);
        // #3292: the figures of the previous period must pass the comparison rule themselves.
        $comparisonWithheld = $comparison instanceof OverviewComparisonPeriod && $this->isWithheld($context, $scope, $comparison);
        $comparisonLacksData = !$comparisonWithheld && $comparison instanceof OverviewComparisonPeriod
            && $this->comparisonCoverage->lacksData($context->filter->scope, $scope, $comparison);
        if ($comparisonWithheld || $comparisonLacksData) {
            $comparison = null;
        }

        $benchmarkReport = $this->selfBenchmarkFactory->build($context, $comparison);
        $benchmarkingUrl = $this->navigationUrlBuilder->build($request, 'app_stats_benchmarking');

        return new OverviewSelfBenchmarkFrameViewModel(
            $this->executiveKpiFactory->build($context, $benchmarkReport, $comparison),
            $this->hospitalInsightsProvider->build(
                $benchmarkReport,
                $comparison,
                $benchmarkingUrl,
                $reportingPeriodLabel,
            ),
            $benchmarkReport->suppressRatios,
            $benchmarkingUrl,
            $comparison,
            $comparisonWithheld,
            $comparisonLacksData,
            $comparisonLacksData && $this->comparisonCoverage->mayNameMissingData($scope, $this->viewer->ownHospitalIds($context->user)),
        );
    }

    private function isWithheld(StatisticsContext $context, StatisticsScopeCriteria $scope, OverviewComparisonPeriod $period): bool
    {
        return $this->comparisonPrivacyGate->isWithheld(
            $context->user,
            $scope,
            $period->comparison,
            $context->drawerFilter,
        );
    }
}
