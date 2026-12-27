<?php

declare(strict_types=1);

namespace App\Statistics\ClosureAnalytics\UI\Http\Controller;

use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\StatisticsQueryValue;
use App\Statistics\ClosureAnalytics\Application\ClosureAnalyticsCriteriaFactory;
use App\Statistics\ClosureAnalytics\Application\DTO\ClosureAnalyticsFilter;
use App\Statistics\ClosureAnalytics\Application\Timeline\ClosureTimelineLane;
use App\Statistics\ClosureAnalytics\Application\Timeline\ClosureTimelineLevel;
use App\Statistics\ClosureAnalytics\Application\Timeline\ClosureTimelineMonthTable;
use App\Statistics\ClosureAnalytics\Application\Timeline\ClosureTimelineView;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeClock;
use App\Statistics\ClosureAnalytics\Infrastructure\Query\ClosureTemporalQuery;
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

/** The "Timeline" tab of the closure analytics and its lazy frames. */
#[IsGranted(UserRole::PARTICIPANT)]
final class ClosureTimelineController extends AbstractController
{
    use AssignedScopeRedirectTrait;

    public function __construct(
        private readonly ClosureAnalyticsCriteriaFactory $criteriaFactory,
        private readonly ClosureAnalyticsScopeRedirector $scopeRedirector,
        private readonly ClosurePageVariablesFactory $pageVariables,
        private readonly ClosureTemporalQuery $temporalQuery,
        private readonly ClosureDataCoverageFactory $dataCoverage,
    ) {
    }

    #[Route('/statistics/closure-analytics/timeline', name: 'app_stats_closure_analytics_timeline', methods: ['GET'])]
    public function timeline(
        Request $request,
        #[CurrentUser] ?User $user,
        #[ValueResolver(StatisticsFilterValueResolver::class)] StatisticsFilter $filter,
        #[ValueResolver(ClosureAnalyticsFilterValueResolver::class)] ClosureAnalyticsFilter $closureFilter,
    ): Response {
        $redirect = $this->redirectAssignedScope($request, $user, 'app_stats_closure_analytics_timeline');
        if ($redirect instanceof Response) {
            return $redirect;
        }

        return $this->render('@Statistics/closure_analytics/timeline.html.twig', [
            ...$this->pageVariables->createWithTabs($request, $user, $filter, $closureFilter, 'app_stats_closure_analytics_timeline', 'timeline'),
            'timelineFrameUrl' => $this->generateUrl(
                'app_stats_closure_analytics_timeline_frame',
                $request->query->all(),
            ),
            'timelineCoverageFrameUrl' => $this->generateUrl('app_stats_closure_analytics_timeline_coverage_frame', $request->query->all()),
        ]);
    }

    #[Route('/statistics/closure-analytics/timeline/frame', name: 'app_stats_closure_analytics_timeline_frame', methods: ['GET'])]
    public function frame(
        Request $request,
        #[CurrentUser] ?User $user,
        #[ValueResolver(StatisticsFilterValueResolver::class)] StatisticsFilter $filter,
        #[ValueResolver(ClosureAnalyticsFilterValueResolver::class)] ClosureAnalyticsFilter $closureFilter,
    ): Response {
        $redirect = $this->redirectAssignedScope($request, $user, 'app_stats_closure_analytics_timeline_frame');
        if ($redirect instanceof Response) {
            return $redirect;
        }

        $criteria = $this->criteriaFactory->create($user, $filter, $closureFilter);
        $view = ClosureTimelineView::create($filter->period, $criteria->period, $this->level($request), $this->date($request));
        $criteria = $criteria->withPeriod($view->bounds);

        $months = null;
        $lanes = [];
        if (ClosureTimelineLevel::Months === $view->level) {
            $totals = $this->temporalQuery->fetchMonthTotals($criteria);
            $months = ClosureTimelineMonthTable::create($totals['months'], $totals['years'], $view->bounds, ClosureVolumeClock::now());
        } else {
            $lanes = ClosureTimelineLane::fromSegments($this->temporalQuery->fetchTimelineSegments($criteria), $view->bounds);
        }

        $query = $request->query->all();
        unset($query['timeline_grain'], $query['timeline_from']);

        return $this->render('@Statistics/closure_analytics/_timeline_frame.html.twig', [
            'period' => $filter->period,
            'view' => $view,
            'total' => $this->temporalQuery->fetchMetrics($criteria),
            'months' => $months,
            'lanes' => $lanes,
            'severalHospitals' => \count($criteria->scope->hospitalIds ?? []) > 1,
            'query' => $query,
            'detailQuery' => $request->query->all(),
        ]);
    }

    #[Route('/statistics/closure-analytics/timeline/coverage', name: 'app_stats_closure_analytics_timeline_coverage_frame', methods: ['GET'])]
    public function timelineCoverage(
        Request $request,
        #[CurrentUser] ?User $user,
        #[ValueResolver(StatisticsFilterValueResolver::class)] StatisticsFilter $filter,
        #[ValueResolver(ClosureAnalyticsFilterValueResolver::class)] ClosureAnalyticsFilter $closureFilter,
    ): Response {
        $redirect = $this->redirectAssignedScope($request, $user, 'app_stats_closure_analytics_timeline_coverage_frame');
        if ($redirect instanceof Response) {
            return $redirect;
        }
        $criteria = $this->criteriaFactory->create($user, $filter, $closureFilter);

        return $this->render('@Statistics/closure_analytics/_timeline_coverage_frame.html.twig', [
            'dataCoverage' => $this->dataCoverage->create($user, $criteria),
            'coveragePeriod' => $criteria->period,
            'severalHospitals' => \count($criteria->scope->hospitalIds ?? []) > 1,
            'now' => ClosureVolumeClock::now(),
        ]);
    }

    /**
     * Links saved before #3325 can contain `event`, a second name of the day view.
     */
    private function level(Request $request): ?ClosureTimelineLevel
    {
        $value = StatisticsQueryValue::text($request->query, 'timeline_grain');

        return 'event' === $value ? ClosureTimelineLevel::Day : ClosureTimelineLevel::tryFrom($value);
    }

    /**
     * `timeline_from` as the links write it (`Y-m-d`); anything else, also a relative value such as "today" that
     * would read the wall clock, is ignored (#2181).
     */
    private function date(Request $request): ?\DateTimeImmutable
    {
        $date = StatisticsQueryValue::parseDate(StatisticsQueryValue::text($request->query, 'timeline_from'));

        return null !== $date ? new \DateTimeImmutable($date, ClosureVolumeClock::zone()) : null;
    }
}
