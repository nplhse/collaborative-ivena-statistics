<?php

declare(strict_types=1);

namespace App\Statistics\UI\Http\Controller;

use App\Statistics\Application\CellSuppression\CellSuppressionViewer;
use App\Statistics\Application\DTO\StatisticsDrawerFilter;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\DTO\StatisticWidgetNavigationTarget;
use App\Statistics\Application\Overview\OverviewForcedAllocationComparisonFactory;
use App\Statistics\ClosedDepartmentAssignments\Application\ClosedDepartmentAssignmentsCriteriaFactory;
use App\Statistics\ClosedDepartmentAssignments\Application\ClosedDepartmentAssignmentsService;
use App\Statistics\ClosedDepartmentAssignments\Application\ClosedDepartmentComparisonCheck;
use App\Statistics\ClosedDepartmentAssignments\UI\Http\Controller\ClosedDepartmentChartPayloadFactory;
use App\Statistics\ClosureAnalytics\Application\ClosureOverviewSummaryFactory;
use App\Statistics\ClosureAnalytics\Application\DTO\ClosureOverviewSummary;
use App\Statistics\ClosureAnalytics\UI\Http\Controller\ClosureAnalyticsChartPayloadFactory;
use App\User\Domain\Entity\User;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\ValueResolver;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Forced allocations and closures on the statistics overview (#3199).
 */
final class OverviewCapacityController extends AbstractController
{
    public function __construct(
        private readonly ClosedDepartmentAssignmentsCriteriaFactory $criteriaFactory,
        private readonly ClosedDepartmentComparisonCheck $comparisonCheck,
        private readonly ClosedDepartmentAssignmentsService $forcedAllocations,
        private readonly ClosedDepartmentChartPayloadFactory $forcedPayloadFactory,
        private readonly OverviewForcedAllocationComparisonFactory $forcedComparisonFactory,
        private readonly ClosureOverviewSummaryFactory $closureSummaryFactory,
        private readonly ClosureAnalyticsChartPayloadFactory $closurePayloadFactory,
        private readonly CellSuppressionViewer $cellSuppressionViewer,
    ) {
    }

    #[Route('/statistics/overview/capacity', name: 'app_stats_overview_capacity', methods: ['GET'])]
    public function frame(
        #[CurrentUser] ?User $user,
        #[ValueResolver(StatisticsFilterValueResolver::class)] StatisticsFilter $filter,
        #[ValueResolver(StatisticsDrawerFilterValueResolver::class)] StatisticsDrawerFilter $drawerFilter,
    ): Response {
        $criteria = $this->criteriaFactory->create($user, $filter, false, $drawerFilter);
        if ($this->comparisonCheck->isWithheld($user, $criteria)) {
            return $this->render('@Statistics/dashboard/_overview_frame_withheld.html.twig', ['frameId' => 'stats-overview-capacity']);
        }

        $cells = $this->cellSuppressionViewer->context($user);
        $forced = $this->forcedAllocations->buildSummary($criteria, $cells);
        $hasForced = $forced->kpis->totalCount > 0;
        // Closures have no patient, so the filter drawer cannot apply to them.
        $closures = $drawerFilter->isActive() ? null : $this->closureSummaryFactory->create($user, $filter);

        return $this->render('@Statistics/dashboard/_overview_capacity_frame.html.twig', [
            'forced' => $hasForced ? $forced : null,
            // Without closures there is room for the change against the previous period.
            'forcedComparison' => $hasForced && !$closures instanceof ClosureOverviewSummary
                ? $this->forcedComparisonFactory->create($user, $criteria, $forced->kpis, $cells)
                : null,
            'forcedPayload' => ['timeSeries' => $this->forcedPayloadFactory->createSummary($forced->timeSeries, $forced->heatmap)['timeSeries']],
            'forcedLink' => new StatisticWidgetNavigationTarget('stats.overview.capacity.link_forced', 'app_stats_closed_department_assignments'),
            'closures' => $closures,
            'closurePayload' => $closures instanceof ClosureOverviewSummary ? $this->closurePayloadFactory->overviewSummary($closures) : null,
            'closureLink' => new StatisticWidgetNavigationTarget('stats.overview.capacity.link_closures', 'app_stats_closure_analytics'),
        ]);
    }
}
