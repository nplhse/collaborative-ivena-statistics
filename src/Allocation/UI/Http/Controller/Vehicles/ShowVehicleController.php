<?php

declare(strict_types=1);

namespace App\Allocation\UI\Http\Controller\Vehicles;

use App\Allocation\Application\Contracts\VehicleReviewReaderInterface;
use App\Allocation\Application\Security\VehicleReviewAttribute;
use App\Allocation\Domain\Entity\Vehicle;
use App\Allocation\Domain\Enum\VehicleStatus;
use App\Allocation\UI\Http\Controller\Review\FreeTextReviewScope;
use App\User\Domain\Entity\User;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Read-only details of a vehicle spelling (#3241). Decisions are made on the review page.
 */
#[IsGranted(VehicleReviewAttribute::VIEW)]
final class ShowVehicleController extends AbstractController
{
    public function __construct(
        private readonly VehicleReviewReaderInterface $query,
        private readonly FreeTextReviewScope $scope,
    ) {
    }

    #[Route('/tools/vehicle-review/{id}/details', name: 'app_tools_vehicle_review_show', requirements: ['id' => Requirement::DIGITS], methods: ['GET'])]
    public function __invoke(Vehicle $vehicle, #[CurrentUser] User $user, Request $request): Response
    {
        $hospitalIds = $this->scope->hospitalIds($user);
        $vehicleId = (int) $vehicle->getId();
        $occurrences = $this->query->occurrences($vehicleId, $hospitalIds);
        if (0 === $occurrences) {
            throw $this->createNotFoundException();
        }

        // On the review page of an alias only administrators can do something: unlink it.
        $isOpen = VehicleStatus::PROPOSED === $vehicle->getStatus() && !$vehicle->getAliasOf() instanceof Vehicle;

        return $this->render('@Allocation/vehicles/show_vehicle.html.twig', [
            'vehicle' => $vehicle,
            'occurrences' => $occurrences,
            'prefix_counts' => $this->query->prefixCounts($vehicleId, $hospitalIds),
            'allocation_areas' => $this->query->allocationDispatchAreas($vehicleId, $hospitalIds),
            'sample_allocations' => $this->query->sampleAllocations($vehicleId, $hospitalIds),
            // The occurrences of the aliases are not limited to hospitals, so only administrators see them.
            'aliases' => $this->isGranted(VehicleReviewAttribute::CORRECT, $vehicle) ? $this->query->aliasesOf($vehicleId) : [],
            'can_decide' => $this->isGranted($isOpen ? VehicleReviewAttribute::DECIDE : VehicleReviewAttribute::CORRECT, $vehicle),
            'worklist_query' => array_filter(['search' => $request->query->getString('search')]),
        ]);
    }
}
