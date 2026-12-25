<?php

declare(strict_types=1);

namespace App\Statistics\UI\Http\Controller;

use App\Statistics\Application\CellSuppression\CellSuppressionContext;
use App\Statistics\Application\CellSuppression\CellSuppressionViewer;
use App\Statistics\Application\ClinicalFeaturesProvider;
use App\Statistics\Application\ComparisonPrivacyGate;
use App\Statistics\Application\DTO\StatisticsContext;
use App\Statistics\Application\DTO\StatisticsDrawerFilter;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\DTO\StatisticsFilterPeriod;
use App\Statistics\Application\HospitalSummaryProvider;
use App\Statistics\Application\Overview\OverviewDefaultPeriodResolver;
use App\Statistics\Application\Overview\OverviewExecutiveDashboardAssembler;
use App\Statistics\Application\Overview\OverviewKpiPresentationFactory;
use App\Statistics\Application\Overview\OverviewPortalNavigationFactory;
use App\Statistics\Application\StatisticsContextFactory;
use App\Statistics\Application\StatisticsPeriodResolver;
use App\Statistics\Application\StatisticsQueryKeys;
use App\Statistics\Application\StatisticsScopeResolver;
use App\Statistics\Application\StatisticsSourceDataProbe;
use App\Statistics\Application\TimeSeries\TimeSeriesDataLevels;
use App\Statistics\Application\Widget\OfferedWidgets;
use App\Statistics\Application\Widget\StatisticsWidgetRegistry;
use App\Statistics\ClosureAnalytics\Application\ClosureOverviewSummaryFactory;
use App\Statistics\Infrastructure\Query\Overview\GetOverviewDashboardMetricsQuery;
use App\Statistics\Infrastructure\Query\Overview\OverviewQueryCriteria;
use App\Statistics\UI\Http\Navigation\ComparisonWidenUrlBuilder;
use App\Statistics\UI\Http\Navigation\StatisticsNavigationUrlBuilder;
use App\User\Domain\Entity\User;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\ValueResolver;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Translation\TranslatableMessage;

final class DashboardController extends AbstractController
{
    public function __construct(
        private readonly HospitalSummaryProvider $hospitalSummaryProvider,
        private readonly ClinicalFeaturesProvider $clinicalFeaturesProvider,
        private readonly StatisticsContextFactory $statisticsContextFactory,
        private readonly StatisticsPageViewModelFactory $statisticsPageViewModelFactory,
        private readonly StatisticsPublicScopeRedirector $publicScopeRedirector,
        private readonly StatisticsExplorerViewModelFactory $statisticsExplorerViewModelFactory,
        private readonly StatisticsScopeResolver $statisticsScopeResolver,
        private readonly GetOverviewDashboardMetricsQuery $overviewDashboardMetricsQuery,
        private readonly OverviewPeriodViewModelFactory $overviewPeriodViewModelFactory,
        private readonly OverviewExecutiveDashboardAssembler $executiveDashboardAssembler,
        private readonly OverviewDefaultPeriodResolver $overviewDefaultPeriodResolver,
        private readonly OverviewPortalNavigationFactory $overviewPortalNavigationFactory,
        private readonly OverviewKpiPresentationFactory $overviewKpiPresentationFactory,
        private readonly StatisticsNavigationUrlBuilder $navigationUrlBuilder,
        private readonly AnalysisContextViewModelFactory $analysisContextViewModelFactory,
        private readonly ComparisonPrivacyGate $comparisonPrivacyGate,
        private readonly ComparisonWidenUrlBuilder $comparisonWidenUrlBuilder,
        private readonly StatisticsFilterDrawerViewModelFactory $filterDrawerViewModelFactory,
        private readonly CellSuppressionViewer $cellSuppressionViewer,
        private readonly StatisticsSourceDataProbe $sourceDataProbe,
        private readonly TimeSeriesDataLevels $dataLevels,
        private readonly StatisticsWidgetRegistry $widgetRegistry,
        private readonly OfferedWidgets $offeredWidgets,
        private readonly ClosureOverviewSummaryFactory $closureSummaryFactory,
    ) {
    }

    #[Route('/statistics/', name: 'app_stats_dashboard', methods: ['GET'])]
    public function index(
        Request $request,
        #[CurrentUser] ?User $user,
        #[ValueResolver(StatisticsFilterValueResolver::class)] StatisticsFilter $filter,
        #[ValueResolver(StatisticsDrawerFilterValueResolver::class)] StatisticsDrawerFilter $drawerFilter,
    ): Response {
        $publicRedirect = $this->publicScopeRedirector->maybeRedirectPayload($request, $filter);
        if (null !== $publicRedirect) {
            return $this->redirectToRoute('app_stats_dashboard', $publicRedirect['query']);
        }

        if (!$request->query->has('period')) {
            $contextForPeriod = $this->statisticsContextFactory->create($user, $filter);
            $defaultPeriod = $this->overviewDefaultPeriodResolver->resolveDefaultPeriod($contextForPeriod);
            if (StatisticsFilterPeriod::Last12Months === $defaultPeriod) {
                $query = $request->query->all();
                $query['period'] = StatisticsFilterPeriod::Last12Months->value;

                return $this->redirectToRoute('app_stats_dashboard', $query);
            }

            // Shared factory defaults to rolling 12 months. Overview keeps all (whole history)
            // when that window has too little monthly coverage, without putting
            // period on the URL.
            if (StatisticsFilterPeriod::AllTime !== $filter->period) {
                $filter = new StatisticsFilter(
                    $filter->scope,
                    $filter->hospitalId,
                    $filter->cohortType,
                    StatisticsFilterPeriod::AllTime,
                    $filter->referenceYear,
                    $filter->referenceMonth,
                    $filter->referenceQuarter,
                    $filter->notice,
                    $filter->requiresPublicRedirect,
                    $filter->stateId,
                    $filter->dispatchAreaId,
                );
            }
        }

        // #1041: every number of the overview reads the filter drawer, like Top Lists.
        $context = $this->statisticsContextFactory->create($user, $filter, drawerFilter: $drawerFilter);
        $scopeCriteria = $this->statisticsScopeResolver->resolveCriteria($context);
        $periodBounds = StatisticsPeriodResolver::resolve($filter);
        $comparisonWithheld = $this->comparisonPrivacyGate->isWithheld($user, $scopeCriteria, $periodBounds, $context->drawerFilter);
        $metricsCriteria = OverviewQueryCriteria::fromPeriodBounds(
            $periodBounds,
            $scopeCriteria->hospitalIds,
            $scopeCriteria->dispatchAreaId,
            drawerFilter: $context->drawerFilter,
        );
        $overviewMetrics = ($this->overviewDashboardMetricsQuery)($metricsCriteria);
        // #1858: small cells are hidden from restricted viewers.
        $cells = $comparisonWithheld
            ? CellSuppressionContext::none()
            : $this->cellSuppressionViewer->context($user)->with($overviewMetrics->hospitalsByCell);
        $pageViewModel = $this->statisticsPageViewModelFactory->create(
            $request,
            'app_stats_dashboard',
            $user,
            $filter,
        );
        $overviewPeriodViewModel = $this->overviewPeriodViewModelFactory->create($request, 'app_stats_dashboard', $filter);

        if ($pageViewModel->showUnscopedHint) {
            $this->addFlash('info', new TranslatableMessage('stats.overview.hospital_summary.unscoped_hint', domain: 'statistics'));
        }
        $executiveDashboard = $this->executiveDashboardAssembler->build(
            $request,
            $context,
            $overviewMetrics,
            $cells,
        );

        // #1785: lazy frames resolve their own filter, so they get the period this page resolved when the URL has none.
        $frameQuery = $request->query->has(StatisticsQueryKeys::PERIOD)
            ? []
            : [StatisticsQueryKeys::PERIOD => $filter->period->value];

        return $this->render('@Statistics/dashboard/index.html.twig', [
            'dataQualityLazyLoad' => true,
            'dataQualityDrawerUrl' => $this->navigationUrlBuilder->build($request, 'app_stats_data_quality_drawer', $frameQuery),
            'overviewTopReportsUrl' => $this->navigationUrlBuilder->build($request, 'app_stats_overview_top_reports', $frameQuery),
            'overviewSelfBenchmarkUrl' => $this->navigationUrlBuilder->build($request, 'app_stats_overview_self_benchmark', $frameQuery),
            'overviewCapacityUrl' => $this->navigationUrlBuilder->build($request, 'app_stats_overview_capacity', $frameQuery),
            // The placeholder has the layout that the selection allows.
            'overviewCapacityWithClosures' => $this->closureSummaryFactory->supports($user, $filter, $drawerFilter),
            'isochroneOriginMapUrl' => $this->navigationUrlBuilder->build($request, 'app_stats_isochrone_origin_map', $frameQuery),
            'overviewWidgetFrames' => $comparisonWithheld ? [] : $this->widgetFrames($request, $context, $frameQuery),
            'executiveDashboard' => $executiveDashboard,
            'comparisonWithheld' => $comparisonWithheld,
            'caseCountIncomplete' => !$comparisonWithheld && $this->dataLevels->isIncomplete($scopeCriteria, $periodBounds, $cells),
            'emptySelection' => !$comparisonWithheld && 0 === $overviewMetrics->scopedTotal ? [
                'hasSourceData' => $this->sourceDataProbe->hasSourceData($user, $filter),
                'canImport' => $this->sourceDataProbe->canImport($user),
            ] : null,
            'comparisonWidenUrl' => $comparisonWithheld ? $this->comparisonWidenUrlBuilder->build(
                $request,
                'app_stats_dashboard',
                $context,
                fn (StatisticsContext $candidate): bool => $this->comparisonPrivacyGate->isWithheld(
                    $user,
                    $this->statisticsScopeResolver->resolveCriteria($candidate),
                    StatisticsPeriodResolver::resolve($candidate->filter),
                    $candidate->drawerFilter,
                ),
            ) : null,
            'overviewPortalLinks' => $this->overviewPortalNavigationFactory->build(),
            'overviewKpiMetricLabelKeys' => $this->overviewKpiPresentationFactory->metricLabelKeys($filter),
            'hospitalSummaryWidgets' => $this->hospitalSummaryProvider->build($context, $overviewMetrics, $cells),
            'clinicalFeatureWidgets' => $this->clinicalFeaturesProvider->build($context, $overviewMetrics, $cells),
            'statisticsFilter' => $pageViewModel->filter,
            'statsScopeUrls' => $pageViewModel->scopeUrls,
            'statsHospitalUrls' => $pageViewModel->hospitalUrls,
            'cohortScopeChoices' => $pageViewModel->cohortScopeChoices,
            'statsCohortDropdownSelectedName' => $pageViewModel->cohortDropdownSelectedName,
            'statsScopePrimaryMenu' => $pageViewModel->scopePrimaryMenu,
            'statsScopeSecondaryMenu' => $pageViewModel->scopeSecondaryMenu,
            'statsShowScopeSecondaryPicker' => $pageViewModel->showScopeSecondaryPicker,
            'statsScopePrimaryDropdownLabel' => $pageViewModel->scopePrimaryDropdownLabel,
            'statsScopeSecondaryDropdownLabel' => $pageViewModel->scopeSecondaryDropdownLabel,
            'statsPeriodUrls' => $pageViewModel->periodUrls,
            'accessibleHospitals' => $pageViewModel->accessibleHospitals,
            'statsHospitalDropdownSelectedName' => $pageViewModel->hospitalDropdownSelectedName,
            'isLoggedIn' => $pageViewModel->isLoggedIn,
            'statisticsHeadingScope' => $pageViewModel->headingScope,
            'statisticsHeadingPeriod' => $overviewPeriodViewModel->headingLabel,
            'overviewPeriodViewModel' => $overviewPeriodViewModel,
            'statsUseOverviewPeriodControls' => true,
            'statsShowFilterDrawer' => true,
            'statsFilterDrawer' => $this->filterDrawerViewModelFactory->create($request),
            'statsFilterDrawerResetUrl' => $this->navigationUrlBuilder->build(
                $request,
                'app_stats_dashboard',
                removeKeys: StatisticsQueryKeys::DRAWER_FILTERS,
            ),
            'statsAnalysisContext' => $this->analysisContextViewModelFactory->create(
                $request,
                'app_stats_dashboard',
                $user,
                $filter,
                $pageViewModel->headingScope,
                $overviewPeriodViewModel->headingLabel,
            ),
            'statsExplorerSections' => $this->statisticsExplorerViewModelFactory->create($request, 'dashboard'),
        ]);
    }

    /**
     * One lazy frame per plugin with a widget for this viewer and scope (ADR 059, #2844). The widgets do not know the
     * filter drawer, so they are left out while it is active.
     *
     * @param array<string, string> $frameQuery
     *
     * @return array<string, string> plugin key => URL of the frame
     */
    private function widgetFrames(Request $request, StatisticsContext $context, array $frameQuery): array
    {
        if (true === $context->drawerFilter?->isActive()) {
            return [];
        }

        $frames = [];
        foreach ($this->widgetRegistry->all() as $provider) {
            if ([] !== $this->offeredWidgets->of($provider, $context)) {
                $frames[$provider::pluginKey()] = $this->navigationUrlBuilder->build($request, 'app_stats_overview_widgets', [...$frameQuery, 'pluginKey' => $provider::pluginKey()]);
            }
        }

        return $frames;
    }
}
