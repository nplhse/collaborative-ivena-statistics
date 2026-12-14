<?php

declare(strict_types=1);

namespace App\Statistics\CaseFlow\UI\Http\Controller;

use App\Statistics\Application\CellSuppression\CellSuppressionViewer;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\StatisticsQueryKeys;
use App\Statistics\CaseFlow\Application\CaseFlowComparisonCheck;
use App\Statistics\CaseFlow\Application\CaseFlowCriteriaFactory;
use App\Statistics\CaseFlow\Application\GeographicSegment\GeographicSegment;
use App\Statistics\CaseFlow\Application\GeographicSegment\GeographicSegmentCatalogService;
use App\Statistics\CaseFlow\Application\GeographicSegment\GeographicSegmentProfileDimension;
use App\Statistics\CaseFlow\Application\GeographicSegment\GeographicSegmentProfileService;
use App\Statistics\UI\Http\Controller\StatisticsFilterValueResolver;
use App\User\Domain\Entity\User;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\ValueResolver;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class CaseFlowSegmentProfileController extends AbstractController
{
    public function __construct(
        private readonly CaseFlowCriteriaFactory $criteriaFactory,
        private readonly GeographicSegmentCatalogService $segmentCatalogService,
        private readonly GeographicSegmentProfileService $profileService,
        private readonly CaseFlowComparisonCheck $comparisonCheck,
        private readonly CellSuppressionViewer $cellSuppressionViewer,
    ) {
    }

    #[Route('/statistics/case-flow/segment-profile', name: 'app_stats_case_flow_segment_profile', methods: ['GET'])]
    public function frame(
        Request $request,
        #[CurrentUser] ?User $user,
        #[ValueResolver(StatisticsFilterValueResolver::class)] StatisticsFilter $filter,
    ): Response {
        $criteria = $this->criteriaFactory->create($user, $filter, $request);
        // #2516: the frame can be called directly; a withheld scope gets an empty frame.
        if ($this->comparisonCheck->isWithheld($user, $criteria)) {
            return $this->render('@Statistics/dashboard/_overview_frame_withheld.html.twig', ['frameId' => 'stats-case-flow-segment-profile-frame']);
        }

        $catalog = $this->segmentCatalogService->build($criteria);
        $selectedSegment = GeographicSegment::tryFromQueryValue($request->query->getString(StatisticsQueryKeys::GEO_SEGMENT));
        $dimension = GeographicSegmentProfileDimension::fromQueryValue(
            $request->query->getString(StatisticsQueryKeys::GEO_PROFILE),
        );

        $profile = $this->profileService->build(
            $criteria,
            $catalog,
            $selectedSegment,
            $dimension,
            $this->cellSuppressionViewer->context($user),
        );

        return $this->render('@Statistics/case_flow/_segment_profile_frame.html.twig', [
            'profile' => $profile,
            'segmentProfileDimension' => $dimension,
            'segmentProfileDimensions' => GeographicSegmentProfileDimension::cases(),
        ]);
    }
}
