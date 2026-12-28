<?php

declare(strict_types=1);

namespace App\Statistics\ClosedDepartmentAssignments\UI\Http\Controller;

use App\Statistics\Application\CellSuppression\CellSuppressionViewer;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\StatisticsDrawerFilterFactory;
use App\Statistics\Application\StatisticsQueryKeys;
use App\Statistics\ClosedDepartmentAssignments\Application\ClosedDepartmentAssignmentsCriteriaFactory;
use App\Statistics\ClosedDepartmentAssignments\Application\ClosedDepartmentAssignmentsService;
use App\Statistics\ClosedDepartmentAssignments\Application\ClosedDepartmentComparisonCheck;
use App\Statistics\UI\Http\Controller\StatisticsFilterValueResolver;
use App\Statistics\UI\Http\Navigation\StatisticsNavigationUrlBuilder;
use App\User\Domain\Entity\User;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\ValueResolver;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class ClosedDepartmentAssignmentsDetailsController extends AbstractController
{
    public function __construct(
        private readonly ClosedDepartmentAssignmentsService $dashboardService,
        private readonly ClosedDepartmentAssignmentsCriteriaFactory $criteriaFactory,
        private readonly ClosedDepartmentChartPayloadFactory $chartPayloadFactory,
        private readonly StatisticsNavigationUrlBuilder $navigationUrlBuilder,
        private readonly ClosedDepartmentComparisonCheck $comparisonCheck,
        private readonly StatisticsDrawerFilterFactory $drawerFilterFactory,
        private readonly CellSuppressionViewer $cellSuppressionViewer,
    ) {
    }

    #[Route('/statistics/closed-department-assignments/details', name: 'app_stats_closed_department_assignments_details', methods: ['GET'])]
    public function frame(
        Request $request,
        #[CurrentUser] ?User $user,
        #[ValueResolver(StatisticsFilterValueResolver::class)] StatisticsFilter $filter,
    ): Response {
        $drawerFilter = $this->drawerFilterFactory->fromRequest($request, ClosedDepartmentAssignmentsCriteriaFactory::HIDDEN_DRAWER_KEYS);
        $criteria = $this->criteriaFactory->create(
            $user,
            $filter,
            $this->isGranted('ROLE_PARTICIPANT'),
            $drawerFilter,
        );
        if ($this->comparisonCheck->isWithheld($user, $criteria)) {
            // #1857: a withheld result renders an empty frame, also when the frame URL is called directly.
            return $this->render('@Statistics/dashboard/_overview_frame_withheld.html.twig', ['frameId' => 'stats-closed-department-details']);
        }
        $result = $this->dashboardService->buildDetails($criteria, $this->cellSuppressionViewer->context($user));

        return $this->render('@Statistics/closed_department_assignments/_details_frame.html.twig', [
            'dashboard' => $result,
            'chartPayload' => $this->chartPayloadFactory->createTransport($result->transport),
            'statisticsFilter' => $filter,
            'filterResetUrl' => $drawerFilter->isActive() ? $this->navigationUrlBuilder->build(
                $request,
                'app_stats_closed_department_assignments',
                removeKeys: StatisticsQueryKeys::DRAWER_FILTERS,
            ) : null,
            'isochroneOriginMapUrl' => $this->navigationUrlBuilder->build(
                $request,
                'app_stats_isochrone_origin_map',
                ['departmentWasClosed' => 1],
            ),
        ]);
    }
}
