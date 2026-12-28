<?php

declare(strict_types=1);

namespace App\Allocation\UI\Http\Controller\Hospitals;

use App\Allocation\Application\Explore\Catalog\CatalogActionFactory;
use App\Allocation\Application\Explore\Catalog\CatalogAllocationYearUrlFactory;
use App\Allocation\Application\Explore\Catalog\CatalogOrientationMapFactory;
use App\Allocation\Application\Service\HospitalPermissionAccess;
use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Enum\HospitalPermission;
use App\Allocation\Infrastructure\Query\Catalog\CatalogCoverageQuery;
use App\Allocation\Infrastructure\Repository\HospitalAccessGrantRepository;
use App\Allocation\Infrastructure\Repository\HospitalAssignmentRequestRepository;
use App\Allocation\Infrastructure\Repository\HospitalShortNameRepository;
use App\Allocation\Infrastructure\Security\Voter\HospitalVoter;
use App\Shared\UI\Http\Routing\OpensById;
use App\User\Domain\Entity\User;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

final class ShowHospitalController extends AbstractController
{
    public function __construct(
        private readonly CatalogOrientationMapFactory $orientationMapFactory,
        private readonly CatalogCoverageQuery $coverageQuery,
        private readonly CatalogActionFactory $actionFactory,
        private readonly CatalogAllocationYearUrlFactory $yearUrlFactory,
        private readonly HospitalPermissionAccess $hospitalPermissionAccess,
        private readonly HospitalAccessGrantRepository $hospitalAccessGrantRepository,
        private readonly HospitalAssignmentRequestRepository $assignmentRequestRepository,
        private readonly HospitalShortNameRepository $shortNameRepository,
    ) {
    }

    #[OpensById(Hospital::class)]
    #[Route(
        '/explore/hospital/{publicId}',
        name: 'app_explore_hospital_show',
        requirements: ['publicId' => Requirement::UUID],
        methods: ['GET'],
    )]
    public function index(
        #[MapEntity(expr: 'repository.findOneByPublicId(publicId)')] Hospital $hospital,
    ): Response {
        $id = $hospital->getId();
        if (null === $id) {
            throw $this->createNotFoundException();
        }

        $dispatchArea = $hospital->getDispatchArea();
        $user = $this->getUser();
        $revealSensitiveMetrics = $user instanceof User
            && $this->hospitalPermissionAccess->hasPermission($user, $id, HospitalPermission::View);
        $canViewImports = $user instanceof User
            && $this->hospitalPermissionAccess->hasPermission($user, $id, HospitalPermission::Import);
        $canViewBenchmarking = $user instanceof User
            && $this->hospitalPermissionAccess->hasPermission($user, $id, HospitalPermission::Benchmarking);

        $coverage = $this->coverageQuery->forHospital($id, $revealSensitiveMetrics);
        // Who has access (#1240): only for viewers who may manage the grants, as on the access matrix.
        $accessGrants = $this->isGranted(HospitalVoter::MANAGE_ACCESS_GRANTS, $hospital)
            ? $this->hospitalAccessGrantRepository->findForHospital($hospital)
            : null;

        // Participants without access may ask to be assigned (#975); a pending request is shown instead.
        $assignmentRequestState = match (true) {
            !$user instanceof User || $revealSensitiveMetrics => null,
            $this->assignmentRequestRepository->hasPendingForRequesterAndHospital($user, $hospital) => 'pending',
            default => 'available',
        };

        return $this->render('@Allocation/hospitals/show.html.twig', [
            'hospital' => $hospital,
            'assignmentRequestState' => $assignmentRequestState,
            'coverage' => $coverage,
            'actions' => $this->actionFactory->forHospital(
                $id,
                $dispatchArea?->getPublicId()?->toRfc4122(),
                $revealSensitiveMetrics,
                $canViewImports,
                $canViewBenchmarking,
            ),
            'canImport' => $canViewImports,
            'accessGrants' => $accessGrants,
            // IVENA short names (#2646): only for users with access to the hospital, not public.
            'shortNames' => $revealSensitiveMetrics ? $this->shortNameRepository->findForHospital($hospital) : null,
            'yearExploreUrls' => $revealSensitiveMetrics
                ? $this->yearUrlFactory->forYears(['hospitalFilter' => (string) $id], $coverage->years)
                : [],
            'orientationMap' => $this->orientationMapFactory->forHospital(
                $dispatchArea?->getId(),
                $hospital->getLatitude(),
                $hospital->getLongitude(),
                $hospital->getName(),
            ),
        ]);
    }
}
