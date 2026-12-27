<?php

declare(strict_types=1);

namespace App\Statistics\ClosureAnalytics\UI\Http\Controller;

use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\DTO\StatisticsFilterScope;
use App\Statistics\ClosureAnalytics\Application\ClosureAnalyticsCriteriaFactory;
use App\Statistics\ClosureAnalytics\Application\ClosureAnalyticsHospitalScope;
use App\Statistics\ClosureAnalytics\Application\DTO\ClosureAnalyticsFilter;
use App\Statistics\UI\Http\Controller\AnalysisContextScopeMode;
use App\Statistics\UI\Http\Controller\AnalysisContextViewModelFactory;
use App\Statistics\UI\Http\Controller\OverviewPeriodViewModelFactory;
use App\Statistics\UI\Http\Controller\StatisticsPageViewModelFactory;
use App\User\Domain\Entity\User;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Template variables that all closure analytics pages share: filter drawer, scope, period and tabs.
 */
final readonly class ClosurePageVariablesFactory
{
    public function __construct(
        private ClosureAnalyticsCriteriaFactory $criteriaFactory,
        private ClosureAnalyticsFilterViewModelFactory $filterViewModelFactory,
        private StatisticsPageViewModelFactory $pageViewModelFactory,
        private OverviewPeriodViewModelFactory $periodViewModelFactory,
        private AnalysisContextViewModelFactory $analysisContextFactory,
        private ClosureAnalyticsHospitalScope $hospitalScope,
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function create(Request $request, ?User $user, StatisticsFilter $filter, ClosureAnalyticsFilter $closureFilter, string $route): array
    {
        $baseCriteria = $this->criteriaFactory->create($user, $filter);
        $page = $this->pageViewModelFactory->create($request, $route, $user, $filter);
        $period = $this->periodViewModelFactory->create($request, $route, $filter);
        $filterViewModel = $this->filterViewModelFactory->create($baseCriteria, $closureFilter);

        return [
            'closureFilterDrawer' => $filterViewModel,
            'statsFilterDrawer' => $filterViewModel,
            'statsFilterDrawerResetUrl' => $this->urlGenerator->generate(
                $route,
                [...$this->routeParams($request), ...ClosureAnalyticsFilterRequestResolver::withoutFilters($request->query->all())],
            ),
            'statsShowFilterDrawer' => true,
            'statisticsFilter' => $page->filter,
            'statsScopeUrls' => $page->scopeUrls,
            'statsHospitalUrls' => $page->hospitalUrls,
            'cohortScopeChoices' => $page->cohortScopeChoices,
            'statsCohortDropdownSelectedName' => $page->cohortDropdownSelectedName,
            'statsScopePrimaryMenu' => $page->scopePrimaryMenu,
            'statsScopeSecondaryMenu' => $page->scopeSecondaryMenu,
            'statsShowScopeSecondaryPicker' => $page->showScopeSecondaryPicker,
            'statsScopePrimaryDropdownLabel' => $page->scopePrimaryDropdownLabel,
            'statsScopeSecondaryDropdownLabel' => $page->scopeSecondaryDropdownLabel,
            'statsPeriodUrls' => $page->periodUrls,
            'accessibleHospitals' => $page->accessibleHospitals,
            'statsHospitalDropdownSelectedName' => $page->hospitalDropdownSelectedName,
            'isLoggedIn' => $page->isLoggedIn,
            'statisticsHeadingScope' => $page->headingScope,
            'statisticsHeadingPeriod' => $period->headingLabel,
            'overviewPeriodViewModel' => $period,
            'statsUseOverviewPeriodControls' => true,
            'statsAnalysisContext' => $this->analysisContextFactory->create(
                $request,
                $route,
                $user,
                $filter,
                $page->headingScope,
                $period->headingLabel,
                scopeMode: AnalysisContextScopeMode::AssignedHospitals,
            ),
            'closureMissingHospitalAccess' => [] === $this->hospitalScope->allowedHospitalIds($user),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function createWithTabs(
        Request $request,
        ?User $user,
        StatisticsFilter $filter,
        ClosureAnalyticsFilter $closureFilter,
        string $route,
        string $activeTab,
    ): array {
        $variables = $this->create($request, $user, $filter, $closureFilter, $route);
        $tabQuery = $request->query->all();
        unset($tabQuery['page'], $tabQuery['timeline_grain'], $tabQuery['timeline_from']);
        if (!\in_array($filter->scope, [StatisticsFilterScope::Hospital, StatisticsFilterScope::MyHospitals], true)) {
            unset($tabQuery[ClosureAnalyticsFilterRequestResolver::CLOSURE_UNITS]);
        }
        if (!$variables['closureFilterDrawer']['showHospitals']) {
            unset($tabQuery[ClosureAnalyticsFilterRequestResolver::HOSPITALS]);
        }

        return [
            ...$variables,
            'closureAnalyticsActiveTab' => $activeTab,
            'closureAnalyticsTabs' => [
                [
                    'key' => 'overview',
                    'label' => 'stats.closure.tabs.overview',
                    'url' => $this->urlGenerator->generate('app_stats_closure_analytics', $tabQuery),
                ],
                [
                    'key' => 'duration',
                    'label' => 'stats.closure.tabs.duration',
                    'url' => $this->urlGenerator->generate('app_stats_closure_analytics_duration', $tabQuery),
                ],
                [
                    'key' => 'timeline',
                    'label' => 'stats.closure.tabs.timeline',
                    'url' => $this->urlGenerator->generate('app_stats_closure_analytics_timeline', $tabQuery),
                ],
                [
                    'key' => 'events',
                    'label' => 'stats.closure.tabs.events',
                    'url' => $this->urlGenerator->generate('app_stats_closure_analytics_events', $tabQuery),
                ],
                [
                    'key' => 'profiles',
                    'label' => 'stats.closure.tabs.profiles',
                    'url' => $this->urlGenerator->generate('app_stats_closure_analytics_profiles', $tabQuery),
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function routeParams(Request $request): array
    {
        $routeParams = $request->attributes->get('_route_params', []);

        return \is_array($routeParams) ? $routeParams : [];
    }
}
