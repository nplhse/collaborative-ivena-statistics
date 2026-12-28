<?php

declare(strict_types=1);

namespace App\Statistics\ClosureAnalytics\UI\Http\Controller;

use App\Allocation\Application\DTO\CatalogAction;
use App\Shared\Application\DataTable\DataTablePreferenceService;
use App\Shared\UI\Http\DataTablePreferenceQueryState;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\StatisticsQueryValue;
use App\Statistics\ClosureAnalytics\Application\ClosureAllocationExploreUrlFactory;
use App\Statistics\ClosureAnalytics\Application\ClosureAnalyticsCriteriaFactory;
use App\Statistics\ClosureAnalytics\Application\ClosureAnalyticsHospitalScope;
use App\Statistics\ClosureAnalytics\Application\ClosureDetailDayTimelineFactory;
use App\Statistics\ClosureAnalytics\Application\ClosureEventAssignmentPhase;
use App\Statistics\ClosureAnalytics\Application\ClosureEventAssignmentPopulation;
use App\Statistics\ClosureAnalytics\Application\ClosureEventLocalGroupResolver;
use App\Statistics\ClosureAnalytics\Application\ClosureOverlappingAllocationsFinder;
use App\Statistics\ClosureAnalytics\Application\DTO\ClosureAnalyticsFilter;
use App\Statistics\ClosureAnalytics\Application\DTO\ClosureEventRow;
use App\Statistics\ClosureAnalytics\Application\DTO\ClosureIntervalRow;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeClock;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeReadModel;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeReferenceConfig;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeSeriesScope;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeStratum;
use App\Statistics\ClosureAnalytics\Infrastructure\Query\ClosureEventAllocationQuery;
use App\Statistics\ClosureAnalytics\Infrastructure\Query\ClosureEventQuery;
use App\Statistics\ClosureAnalytics\Infrastructure\Query\ClosureIntervalDetailQuery;
use App\Statistics\ClosureAnalytics\Infrastructure\Query\ClosureProfileListQuery;
use App\Statistics\ClosureAnalytics\UI\Twig\ClosureEventTableColumns;
use App\Statistics\ClosureAnalytics\UI\Twig\ClosureIntervalTableColumns;
use App\Statistics\UI\Http\Controller\StatisticsFilterValueResolver;
use App\User\Domain\Entity\User;
use App\User\Domain\Security\UserRole;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\ValueResolver;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\Pagination\PaginatorInterface;

/** The "Events" tab of the closure analytics with the pages of one closure and one interval. */
#[IsGranted(UserRole::PARTICIPANT)]
final class ClosureEventController extends AbstractController
{
    use AssignedScopeRedirectTrait;

    private const string ASSIGNMENTS_FRAME = 'stats-closure-event-assignments';

    public function __construct(
        private readonly ClosureAnalyticsCriteriaFactory $criteriaFactory,
        private readonly ClosureAnalyticsScopeRedirector $scopeRedirector,
        private readonly ClosurePageVariablesFactory $pageVariables,
        private readonly ClosureIntervalDetailQuery $intervalQuery,
        private readonly ClosureEventQuery $eventQuery,
        private readonly ClosureAnalyticsHospitalScope $hospitalScope,
        private readonly PaginatorInterface $paginator,
        private readonly DataTablePreferenceService $dataTablePreferences,
        private readonly ClosureEventTableColumns $eventTableColumns,
        private readonly ClosureIntervalTableColumns $intervalTableColumns,
        private readonly ClosureDetailDayTimelineFactory $detailDayTimelineFactory,
        private readonly ClosureAllocationExploreUrlFactory $allocationExploreUrlFactory,
        private readonly ClosureOverlappingAllocationsFinder $overlappingAllocationsFinder,
        private readonly ClosureVolumeReadModel $volume,
        private readonly ClosureEventAllocationQuery $eventAllocations,
        private readonly ClosureProfileListQuery $profiles,
        private readonly ClosureEventLocalGroupResolver $localGroupResolver,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route('/statistics/closure-analytics/events', name: 'app_stats_closure_analytics_events', methods: ['GET'])]
    public function events(
        Request $request,
        #[CurrentUser] ?User $user,
        #[ValueResolver(StatisticsFilterValueResolver::class)] StatisticsFilter $filter,
        #[ValueResolver(ClosureAnalyticsFilterValueResolver::class)] ClosureAnalyticsFilter $closureFilter,
    ): Response {
        $redirect = $this->redirectAssignedScope($request, $user, 'app_stats_closure_analytics_events');
        if ($redirect instanceof Response) {
            return $redirect;
        }

        return $this->render('@Statistics/closure_analytics/events.html.twig', [
            ...$this->pageVariables->createWithTabs($request, $user, $filter, $closureFilter, 'app_stats_closure_analytics_events', 'events'),
            'detailsFrameUrl' => $this->generateUrl(
                'app_stats_closure_analytics_details',
                $request->query->all(),
            ),
        ]);
    }

    #[Route('/statistics/closure-analytics/events/{eventKey}', name: 'app_stats_closure_analytics_event', requirements: ['eventKey' => '\d+'], methods: ['GET'])]
    public function event(
        string $eventKey,
        Request $request,
        #[CurrentUser] ?User $user,
        #[ValueResolver(StatisticsFilterValueResolver::class)] StatisticsFilter $filter,
        #[ValueResolver(ClosureAnalyticsFilterValueResolver::class)] ClosureAnalyticsFilter $closureFilter,
    ): Response {
        $redirect = $this->redirectAssignedScope($request, $user, 'app_stats_closure_analytics_event', [
            'eventKey' => $eventKey,
        ]);
        if ($redirect instanceof Response) {
            return $redirect;
        }

        $criteria = $this->criteriaFactory->create($user, $filter, $closureFilter);
        $event = $this->eventQuery->fetchEvent($criteria, $eventKey);
        if (!$event instanceof ClosureEventRow
            || !\in_array($event->hospitalId, $this->hospitalScope->allowedHospitalIds($user), true)
        ) {
            throw $this->createNotFoundException();
        }
        $children = $this->eventQuery->fetchChildren($criteria, $eventKey);
        [$timelineDays, $timelineContextTypes] = $this->detailDayTimelineFactory->build(
            $criteria,
            $children,
            $eventKey,
            $request->query->all(),
        );

        if (self::ASSIGNMENTS_FRAME === $request->headers->get('Turbo-Frame')) {
            return $this->renderEventAssignmentsFrame($event, (int) $eventKey, $request);
        }

        $volumeSeriesScope = $this->volumeSeriesScopeFromRequest($request);
        $assignmentVariables = $this->eventAssignmentVariables(
            $event,
            (int) $eventKey,
            $request,
            $volumeSeriesScope->assignmentPopulation(),
        );

        return $this->render('@Statistics/closure_analytics/event.html.twig', [
            'event' => $event,
            'children' => $children,
            'timelineDays' => $timelineDays,
            'timelineContextTypes' => $timelineContextTypes,
            'actions' => $this->allocationActions(
                $filter,
                $closureFilter,
                $event->hospitalId,
                $event->startsAt,
                $event->endsAt,
            ),
            'volumeDetail' => $this->volume->detail(
                $criteria,
                (int) $eventKey,
                $event->hospitalId,
                ClosureVolumeStratum::All,
                $volumeSeriesScope,
            ),
            'volumeScopeToggle' => true,
            'volumeSeriesScope' => $volumeSeriesScope,
            'eventTab' => StatisticsQueryValue::oneOf($request->query, 'tab', ['overview', 'course'], 'overview'),
            ...$assignmentVariables,
            'profileLinks' => $this->profiles->linksForEvent((int) $eventKey, $event->hospitalId, $criteria),
            'localGroups' => $this->localGroupResolver->resolve($event->hospitalId, $eventKey, $children),
        ]);
    }

    #[Route('/statistics/closure-analytics/details', name: 'app_stats_closure_analytics_details', methods: ['GET'])]
    public function details(
        Request $request,
        #[CurrentUser] ?User $user,
        #[ValueResolver(StatisticsFilterValueResolver::class)] StatisticsFilter $filter,
        #[ValueResolver(ClosureAnalyticsFilterValueResolver::class)] ClosureAnalyticsFilter $closureFilter,
    ): Response {
        $redirect = $this->redirectAssignedScope($request, $user, 'app_stats_closure_analytics_details');
        if ($redirect instanceof Response) {
            return $redirect;
        }

        $criteria = $this->criteriaFactory->create(
            $user,
            $filter,
            $closureFilter,
        );
        $requestedTable = ClosureEventTableState::fromRequest($request);
        $intervalView = 'intervals' === $requestedTable->view;
        $columnDefinition = $intervalView ? $this->intervalTableColumns : $this->eventTableColumns;
        $schema = $columnDefinition->preferenceSchema();
        $queryPreferences = DataTablePreferenceQueryState::fromRequest($request);
        $tablePreferences = $this->dataTablePreferences->resolve(
            $user,
            $schema,
            $queryPreferences->visibleColumns,
            $queryPreferences->columnOrder,
            $queryPreferences->pageSize,
        );
        $table = ClosureEventTableState::fromRequest($request, $tablePreferences->pageSize);
        $events = $this->paginator
            ->fromCallbacks(
                fn (int $offset, int $limit): array => $intervalView
                    ? $this->eventQuery->fetchIntervals($criteria, $offset, $limit, $table->sortBy, $table->orderBy)
                    : $this->eventQuery->fetchEvents($criteria, $offset, $limit, $table->sortBy, $table->orderBy),
                fn (): int => $intervalView
                    ? $this->eventQuery->countIntervals($criteria)
                    : $this->eventQuery->countEvents($criteria),
            )
            ->perPage(max(1, $table->limit))
            ->paginate(page: $table->page);

        return $this->render('@Statistics/closure_analytics/_details_frame.html.twig', [
            'events' => $events,
            'table' => $table,
            'columns' => $intervalView ? ClosureIntervalTableColumns::columns() : ClosureEventTableColumns::columns(),
            'tablePreferences' => $tablePreferences,
            'tablePreferenceKey' => $schema->key,
            'tablePreferencesPersisted' => $user instanceof User,
        ]);
    }

    #[Route('/statistics/closure-analytics/intervals/{id<\d+>}', name: 'app_stats_closure_analytics_interval', methods: ['GET'])]
    public function interval(
        int $id,
        Request $request,
        #[CurrentUser] ?User $user,
        #[ValueResolver(StatisticsFilterValueResolver::class)] StatisticsFilter $filter,
        #[ValueResolver(ClosureAnalyticsFilterValueResolver::class)] ClosureAnalyticsFilter $closureFilter,
    ): Response {
        $redirect = $this->redirectAssignedScope($request, $user, 'app_stats_closure_analytics_interval', [
            'id' => $id,
        ]);
        if ($redirect instanceof Response) {
            return $redirect;
        }

        $criteria = $this->criteriaFactory->create($user, $filter, $closureFilter);
        $interval = $this->intervalQuery->fetch($criteria, $id);
        if (!$interval instanceof ClosureIntervalRow
            || !\in_array($interval->hospitalId, $this->hospitalScope->allowedHospitalIds($user), true)
        ) {
            throw $this->createNotFoundException();
        }

        [$timelineDays, $timelineContextTypes] = $this->detailDayTimelineFactory->build(
            $criteria,
            [$interval],
            $interval->eventKey,
            $request->query->all(),
        );

        return $this->render('@Statistics/closure_analytics/interval.html.twig', [
            'interval' => $interval,
            'timelineDays' => $timelineDays,
            'timelineContextTypes' => $timelineContextTypes,
            'overlappingAllocations' => $this->overlappingAllocationsFinder->forIntervals([$interval]),
            'actions' => $this->allocationActions(
                $filter,
                $closureFilter,
                $interval->hospitalId,
                $interval->startsAt,
                $interval->endsAt,
            ),
            'volumeDetail' => $this->volume->detail(
                $criteria,
                (int) $interval->eventKey,
                $interval->hospitalId,
                ClosureVolumeStratum::All,
                ClosureVolumeSeriesScope::Department,
            ),
            'volumeScopeToggle' => false,
            'volumeSeriesScope' => ClosureVolumeSeriesScope::Department,
        ]);
    }

    private function volumeSeriesScopeFromRequest(Request $request): ClosureVolumeSeriesScope
    {
        return 'speciality' === StatisticsQueryValue::text($request->query, 'volumeSeries')
            ? ClosureVolumeSeriesScope::Speciality
            : ClosureVolumeSeriesScope::Department;
    }

    /**
     * @return list<CatalogAction>
     */
    private function allocationActions(
        StatisticsFilter $filter,
        ClosureAnalyticsFilter $closureFilter,
        int $hospitalId,
        \DateTimeImmutable $startsAt,
        \DateTimeImmutable $endsAt,
    ): array {
        return [
            new CatalogAction(
                label: $this->translator->trans('stats.closure.event.view_allocations', [], 'statistics'),
                url: $this->allocationExploreUrlFactory->listUrl(
                    $filter,
                    $closureFilter,
                    $hospitalId,
                    $startsAt,
                    $endsAt,
                ),
                icon: 'tabler:list',
                primary: true,
            ),
        ];
    }

    private function assignmentListFilter(Request $request): ClosureVolumeStratum
    {
        return ClosureVolumeStratum::fromRequest(StatisticsQueryValue::text($request->query, 'assignmentList'));
    }

    /**
     * @return array<string, mixed>
     */
    private function eventAssignmentVariables(
        ClosureEventRow $event,
        int $eventId,
        Request $request,
        ClosureEventAssignmentPopulation $population,
    ): array {
        $listFilter = $this->assignmentListFilter($request);
        $phase = ClosureEventAssignmentPhase::fromRequest(StatisticsQueryValue::text($request->query, 'phase'));
        $counts = $this->eventAllocations->phaseCounts(
            $eventId,
            $event->hospitalId,
            $event->startsAt,
            $event->endsAt,
            $population,
            $listFilter,
        );
        [$phaseFrom, $phaseTo] = $phase->bounds($event->startsAt, $event->endsAt);
        $pageSize = StatisticsQueryValue::intOneOf($request->query, 'assignmentLimit', [25, 50, 100], ClosureEventAllocationQuery::PAGE_SIZE);
        $assignments = $this->paginator
            ->fromCallbacks(
                fn (int $offset, int $limit): array => $this->eventAllocations->assignments(
                    $eventId,
                    $event->hospitalId,
                    $phaseFrom,
                    $phaseTo,
                    $population,
                    $listFilter,
                    $offset,
                    $limit,
                ),
                fn (): int => $counts[$phase->value],
            )
            ->pageParameter('assignmentPage')
            ->perPage($pageSize)
            ->paginate();
        $contextHours = ClosureVolumeReferenceConfig::CONTEXT_HOURS;

        return [
            'assignmentPhase' => $phase,
            'assignmentPopulation' => $population,
            'assignmentListFilter' => $listFilter,
            'assignmentCounts' => $counts,
            'assignmentPhaseBreakdown' => $this->eventAllocations->phaseBreakdown(
                $eventId,
                $event->hospitalId,
                $event->startsAt,
                $event->endsAt,
                $population,
            ),
            'assignmentBeforeFrom' => ClosureVolumeClock::hoursBefore($event->startsAt, $contextHours),
            'assignmentAfterTo' => ClosureVolumeClock::hoursAfter($event->endsAt, $contextHours),
            'assignmentDuringFrom' => $event->startsAt,
            'assignmentDuringTo' => $event->endsAt,
            'assignments' => $assignments,
        ];
    }

    private function renderEventAssignmentsFrame(ClosureEventRow $event, int $eventId, Request $request): Response
    {
        return $this->render('@Statistics/closure_analytics/_event_assignments_frame.html.twig', [
            ...$this->eventAssignmentVariables(
                $event,
                $eventId,
                $request,
                $this->volumeSeriesScopeFromRequest($request)->assignmentPopulation(),
            ),
        ]);
    }
}
