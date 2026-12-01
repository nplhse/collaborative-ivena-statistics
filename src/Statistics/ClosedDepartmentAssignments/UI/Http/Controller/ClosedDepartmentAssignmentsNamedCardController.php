<?php

declare(strict_types=1);

namespace App\Statistics\ClosedDepartmentAssignments\UI\Http\Controller;

use App\Statistics\Application\CellSuppression\CellSuppressionViewer;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\StatisticsDrawerFilterFactory;
use App\Statistics\Application\StatisticsQueryValue;
use App\Statistics\ClosedDepartmentAssignments\Application\ClosedDepartmentAssignmentsCriteriaFactory;
use App\Statistics\ClosedDepartmentAssignments\Application\ClosedDepartmentAssignmentsService;
use App\Statistics\ClosedDepartmentAssignments\Application\ClosedDepartmentComparisonCheck;
use App\Statistics\ClosedDepartmentAssignments\Application\ClosedDepartmentNamedCard;
use App\Statistics\ClosedDepartmentAssignments\Application\DTO\ClosedDepartmentAssignmentsCriteria;
use App\Statistics\ClosedDepartmentAssignments\Infrastructure\Query\ClosedDepartmentMetricsQuery;
use App\Statistics\UI\Http\Controller\StatisticsFilterValueResolver;
use App\Statistics\UI\Http\Navigation\StatisticsNavigationUrlBuilder;
use App\User\Domain\Entity\User;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\ValueResolver;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class ClosedDepartmentAssignmentsNamedCardController extends AbstractController
{
    public function __construct(
        private readonly ClosedDepartmentAssignmentsService $dashboardService,
        private readonly ClosedDepartmentAssignmentsCriteriaFactory $criteriaFactory,
        private readonly ClosedDepartmentMetricsQuery $metricsQuery,
        private readonly StatisticsNavigationUrlBuilder $navigationUrlBuilder,
        private readonly ClosedDepartmentComparisonCheck $comparisonCheck,
        private readonly StatisticsDrawerFilterFactory $drawerFilterFactory,
        private readonly CellSuppressionViewer $cellSuppressionViewer,
    ) {
    }

    #[Route(
        '/statistics/closed-department-assignments/cards/{card}',
        name: 'app_stats_closed_department_assignments_card',
        methods: ['GET'],
    )]
    public function frame(
        Request $request,
        ClosedDepartmentNamedCard $card,
        #[CurrentUser] ?User $user,
        #[ValueResolver(StatisticsFilterValueResolver::class)] StatisticsFilter $filter,
    ): Response {
        $criteria = $this->criteriaFactory->create(
            $user,
            $filter,
            $this->isGranted('ROLE_PARTICIPANT'),
            $this->drawerFilterFactory->fromRequest($request, ClosedDepartmentAssignmentsCriteriaFactory::HIDDEN_DRAWER_KEYS),
        );
        if ($this->comparisonCheck->isWithheld($user, $criteria)) {
            // #1857: a withheld result renders an empty frame, also when the frame URL is called directly.
            return $this->render('@Statistics/dashboard/_overview_frame_withheld.html.twig', ['frameId' => $card->frameId()]);
        }
        $closedCount = $this->closedCount($request, $criteria);
        $topListReport = $card->topListReport();

        return $this->render('@Statistics/closed_department_assignments/_named_card_frame.html.twig', [
            'frameId' => $card->frameId(),
            'titleKey' => $card->titleKey(),
            'testId' => $card->testId(),
            'rows' => $this->dashboardService->buildNamedCard($criteria, $card, $closedCount, $this->cellSuppressionViewer->context($user)),
            'topListUrl' => null === $topListReport
                ? null
                : $this->navigationUrlBuilder->build(
                    $request,
                    'app_stats_top_lists_show',
                    ['report' => $topListReport, 'departmentWasClosed' => 1],
                    ['closedCount', 'card'],
                ),
        ]);
    }

    private function closedCount(
        Request $request,
        ClosedDepartmentAssignmentsCriteria $criteria,
    ): int {
        $closedCount = StatisticsQueryValue::int($request->query, 'closedCount');
        if (null !== $closedCount) {
            return max(0, $closedCount);
        }

        return $this->metricsQuery->fetchKpis(
            $criteria->period->from,
            $criteria->period->toExclusive,
            $criteria->scope,
            $criteria->drawerFilter,
        )->closedCount;
    }
}
