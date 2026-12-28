<?php

declare(strict_types=1);

namespace App\Statistics\ClosureAnalytics\UI\Http\Controller;

use App\Shared\Application\DataTable\DataTablePreferenceService;
use App\Shared\UI\Http\DataTablePreferenceQueryState;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\ClosureAnalytics\Application\ClosureAnalyticsCriteriaFactory;
use App\Statistics\ClosureAnalytics\Application\ClosureAnalyticsHospitalScope;
use App\Statistics\ClosureAnalytics\Application\ClosureMonthCoverage;
use App\Statistics\ClosureAnalytics\Application\ClosureOverviewCache;
use App\Statistics\ClosureAnalytics\Application\ClosureUnitTableRows;
use App\Statistics\ClosureAnalytics\Application\DTO\ClosureAnalyticsCriteria;
use App\Statistics\ClosureAnalytics\Application\DTO\ClosureAnalyticsFilter;
use App\Statistics\ClosureAnalytics\Application\DTO\ClosureDevelopmentSeries;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeBurdenCache;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeClock;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeStratum;
use App\Statistics\ClosureAnalytics\Infrastructure\Query\ClosureCoverageQuery;
use App\Statistics\ClosureAnalytics\Infrastructure\Query\ClosureTemporalQuery;
use App\Statistics\ClosureAnalytics\UI\Twig\ClosureUnitTableColumns;
use App\Statistics\UI\Http\Controller\StatisticsFilterValueResolver;
use App\User\Domain\Entity\User;
use App\User\Domain\Security\UserRole;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\ValueResolver;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\UX\Pagination\PaginatorInterface;

/** The "Overview" tab of the closure analytics and its lazy frames. */
#[IsGranted(UserRole::PARTICIPANT)]
final class ClosureAnalyticsController extends AbstractController
{
    use AssignedScopeRedirectTrait;

    public function __construct(
        private readonly ClosureAnalyticsCriteriaFactory $criteriaFactory,
        private readonly ClosureAnalyticsScopeRedirector $scopeRedirector,
        private readonly ClosurePageVariablesFactory $pageVariables,
        private readonly ClosureOverviewCache $overviewCache,
        private readonly ClosureAnalyticsChartPayloadFactory $chartPayloadFactory,
        private readonly ClosureAnalyticsHospitalScope $hospitalScope,
        private readonly PaginatorInterface $paginator,
        private readonly DataTablePreferenceService $dataTablePreferences,
        private readonly ClosureUnitTableColumns $unitTableColumns,
        private readonly ClosureCoverageQuery $coverage,
        private readonly ClosureTemporalQuery $temporalQuery,
        private readonly ClosureVolumeBurdenCache $burdenCache,
        private readonly ClockInterface $clock,
        private readonly ClosureDataCoverageFactory $dataCoverage,
    ) {
    }

    #[Route('/statistics/closure-analytics', name: 'app_stats_closure_analytics', methods: ['GET'])]
    public function index(
        Request $request,
        #[CurrentUser] ?User $user,
        #[ValueResolver(StatisticsFilterValueResolver::class)] StatisticsFilter $filter,
        #[ValueResolver(ClosureAnalyticsFilterValueResolver::class)] ClosureAnalyticsFilter $closureFilter,
    ): Response {
        $redirect = $this->redirectAssignedScope($request, $user, 'app_stats_closure_analytics');
        if ($redirect instanceof Response) {
            return $redirect;
        }
        $query = $request->query->all();
        $criteria = $this->criteriaFactory->create($user, $filter, $closureFilter);
        $scopedHospitalIds = $criteria->scope->hospitalIds ?? [];
        // Import gaps only make sense for one hospital; the scope already respects access rights.
        $dataCoverageFrameUrl = null;
        if (1 === \count($scopedHospitalIds)) {
            $dataCoverageFrameUrl = $this->generateUrl('app_stats_closure_analytics_overview_coverage', $query);
        }

        // The page is a shell; every block with a closure calculation loads in its own lazy frame (#1012).
        return $this->render('@Statistics/closure_analytics/index.html.twig', [
            ...$this->pageVariables->createWithTabs($request, $user, $filter, $closureFilter, 'app_stats_closure_analytics', 'overview'),
            'durationFrameUrl' => $this->generateUrl('app_stats_closure_analytics_overview_duration', $query),
            // The burden walks every closure hour of the scope; the frame keeps it from delaying the page (#1011).
            'volumeBurdenFrameUrl' => $this->generateUrl('app_stats_closure_analytics_volume_burden', $query),
            'analysisFrameUrl' => $this->generateUrl('app_stats_closure_analytics_overview_analysis', $query),
            'dataCoverageFrameUrl' => $dataCoverageFrameUrl,
        ]);
    }

    #[Route('/statistics/closure-analytics/overview/duration', name: 'app_stats_closure_analytics_overview_duration', methods: ['GET'])]
    public function overviewDuration(
        Request $request,
        #[CurrentUser] ?User $user,
        #[ValueResolver(StatisticsFilterValueResolver::class)] StatisticsFilter $filter,
        #[ValueResolver(ClosureAnalyticsFilterValueResolver::class)] ClosureAnalyticsFilter $closureFilter,
    ): Response {
        $redirect = $this->redirectAssignedScope($request, $user, 'app_stats_closure_analytics_overview_duration');
        if ($redirect instanceof Response) {
            return $redirect;
        }
        $criteria = $this->criteriaFactory->create($user, $filter, $closureFilter);

        return $this->render('@Statistics/closure_analytics/_overview_duration_frame.html.twig', [
            'metrics' => $this->overviewCache->metrics($criteria),
            'hasClosureData' => $this->closureMonths($criteria)->reachesInto($criteria->period),
        ]);
    }

    #[Route('/statistics/closure-analytics/overview/analysis', name: 'app_stats_closure_analytics_overview_analysis', methods: ['GET'])]
    public function overviewAnalysis(
        Request $request,
        #[CurrentUser] ?User $user,
        #[ValueResolver(StatisticsFilterValueResolver::class)] StatisticsFilter $filter,
        #[ValueResolver(ClosureAnalyticsFilterValueResolver::class)] ClosureAnalyticsFilter $closureFilter,
    ): Response {
        $redirect = $this->redirectAssignedScope($request, $user, 'app_stats_closure_analytics_overview_analysis');
        if ($redirect instanceof Response) {
            return $redirect;
        }
        $criteria = $this->criteriaFactory->create($user, $filter, $closureFilter);
        $dashboard = $this->overviewCache->overview($criteria);
        $development = ClosureDevelopmentSeries::create(
            $this->overviewCache->timeSeries($criteria),
            $criteria,
            $this->closureMonths($criteria),
            $this->clock->now(),
        );
        $unitSchema = $this->unitTableColumns->preferenceSchema();
        $unitQueryPreferences = DataTablePreferenceQueryState::fromRequest(
            $request,
            ClosureUnitTableState::COLUMNS_PARAM,
            ClosureUnitTableState::COLUMN_ORDER_PARAM,
            ClosureUnitTableState::LIMIT_PARAM,
        );
        $unitPreferences = $this->dataTablePreferences->resolve(
            $user,
            $unitSchema,
            $unitQueryPreferences->visibleColumns,
            $unitQueryPreferences->columnOrder,
            $unitQueryPreferences->pageSize,
        );
        $unitTable = ClosureUnitTableState::fromRequest(
            $request,
            $unitPreferences->pageSize,
            $unitPreferences->sortBy,
            $unitPreferences->orderBy,
        );
        $unitRows = ClosureUnitTableRows::sorted(
            $dashboard->breakdowns['closure_unit'],
            $dashboard->metrics->closedMinutes,
            $unitTable->sortBy,
            $unitTable->orderBy,
        );

        return $this->render('@Statistics/closure_analytics/_overview_analysis_frame.html.twig', [
            'dashboard' => $dashboard,
            'development' => $development,
            'chartPayload' => $this->chartPayloadFactory->dashboard($development, $dashboard->heatmap),
            'closureMissingHospitalAccess' => [] === $this->hospitalScope->allowedHospitalIds($user),
            'closureUnits' => $this->paginator
                ->fromCallbacks(
                    static fn (int $offset, int $limit): array => \array_slice($unitRows, $offset, $limit),
                    static fn (): int => \count($unitRows),
                )
                ->perPage(max(1, $unitTable->limit))
                ->pageParameter(ClosureUnitTableState::PAGE_PARAM)
                ->paginate($unitTable->page),
            'closureUnitTable' => $unitTable,
            'closureUnitColumns' => ClosureUnitTableColumns::columns(),
            'closureUnitPreferences' => $unitPreferences,
            'closureUnitPreferenceKey' => $unitSchema->key,
            'closureUnitPreferencesPersisted' => $user instanceof User,
            // Links in the frame lead to the page, not to the frame URL.
            'overviewUrl' => $this->generateUrl('app_stats_closure_analytics', $request->query->all()),
        ]);
    }

    #[Route('/statistics/closure-analytics/overview/coverage', name: 'app_stats_closure_analytics_overview_coverage', methods: ['GET'])]
    public function overviewCoverage(
        Request $request,
        #[CurrentUser] ?User $user,
        #[ValueResolver(StatisticsFilterValueResolver::class)] StatisticsFilter $filter,
        #[ValueResolver(ClosureAnalyticsFilterValueResolver::class)] ClosureAnalyticsFilter $closureFilter,
    ): Response {
        $redirect = $this->redirectAssignedScope($request, $user, 'app_stats_closure_analytics_overview_coverage');
        if ($redirect instanceof Response) {
            return $redirect;
        }

        return $this->render('@Statistics/closure_analytics/_overview_coverage_frame.html.twig', [
            'dataCoverage' => $this->dataCoverage->create($user, $this->criteriaFactory->create($user, $filter, $closureFilter)),
            'now' => ClosureVolumeClock::now(),
        ]);
    }

    #[Route('/statistics/closure-analytics/volume-burden', name: 'app_stats_closure_analytics_volume_burden', methods: ['GET'])]
    public function volumeBurden(
        Request $request,
        #[CurrentUser] ?User $user,
        #[ValueResolver(StatisticsFilterValueResolver::class)] StatisticsFilter $filter,
        #[ValueResolver(ClosureAnalyticsFilterValueResolver::class)] ClosureAnalyticsFilter $closureFilter,
    ): Response {
        $redirect = $this->redirectAssignedScope($request, $user, 'app_stats_closure_analytics_volume_burden');
        if ($redirect instanceof Response) {
            return $redirect;
        }
        $criteria = $this->criteriaFactory->create(
            $user,
            $filter,
            $closureFilter,
        );

        return $this->render('@Statistics/closure_analytics/_volume_burden_frame.html.twig', [
            'volumeBurden' => $this->temporalQuery->hasClosures($criteria)
                ? $this->burdenCache->burden($criteria, ClosureVolumeStratum::All)
                : null,
            'hasClosureData' => $this->closureMonths($criteria)->reachesInto($criteria->period),
        ]);
    }

    /**
     * Months with closure data of the hospitals in scope. The scope already follows the hospital filter.
     */
    private function closureMonths(ClosureAnalyticsCriteria $criteria): ClosureMonthCoverage
    {
        return $this->coverage->closureMonths($criteria->scope->hospitalIds ?? []);
    }
}
