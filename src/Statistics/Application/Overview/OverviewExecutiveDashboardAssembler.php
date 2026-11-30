<?php

declare(strict_types=1);

namespace App\Statistics\Application\Overview;

use App\Statistics\Application\CellSuppression\CellSuppressionContext;
use App\Statistics\Application\DTO\StatisticsContext;
use App\Statistics\Application\StatisticsPeriodResolver;
use App\Statistics\Application\StatisticsScopeResolver;
use App\Statistics\Application\TimeSeries\TimeSeriesGrainResolver;
use App\Statistics\Infrastructure\Query\Overview\Dto\OverviewDashboardMetricsResult;
use App\Statistics\Infrastructure\Query\Overview\OverviewQueryCriteria;
use App\Statistics\UI\Http\Navigation\StatisticsNavigationUrlBuilder;
use Symfony\Component\HttpFoundation\Request;

final readonly class OverviewExecutiveDashboardAssembler
{
    public function __construct(
        private StatisticsScopeResolver $scopeResolver,
        private OverviewIndicationSectionFactory $indicationSectionFactory,
        private OverviewPopulationProfileFactory $populationProfileFactory,
        private OverviewChartsFactory $chartsFactory,
        private StatisticsNavigationUrlBuilder $navigationUrlBuilder,
    ) {
    }

    public function build(
        Request $request,
        StatisticsContext $context,
        OverviewDashboardMetricsResult $metrics,
        ?CellSuppressionContext $cells = null,
    ): OverviewExecutiveDashboardViewModel {
        $bounds = StatisticsPeriodResolver::resolve($context->filter);
        $scopeCriteria = $this->scopeResolver->resolveCriteria($context);
        $benchmarkingUrl = $this->navigationUrlBuilder->build($request, 'app_stats_benchmarking');

        return new OverviewExecutiveDashboardViewModel(
            [],
            [],
            $this->indicationSectionFactory->build($request, $context, $metrics->scopedTotal, $cells),
            [],
            ['positive' => [], 'negative' => []],
            false,
            false,
            $benchmarkingUrl,
            $this->populationProfileFactory->build($metrics),
            $this->chartsFactory->build(
                OverviewQueryCriteria::fromPeriodBounds(
                    $bounds,
                    $scopeCriteria->hospitalIds,
                    $scopeCriteria->dispatchAreaId,
                    TimeSeriesGrainResolver::resolve($context->filter->period),
                    $context->drawerFilter,
                ),
                $metrics,
                $cells,
            ),
            [],
        );
    }
}
