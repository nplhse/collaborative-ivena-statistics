<?php

declare(strict_types=1);

namespace App\Allocation\UI\Http\Controller\Vehicles;

use App\Allocation\Application\Contracts\VehicleReviewReaderInterface;
use App\Allocation\Application\Security\VehicleReviewAttribute;
use App\Allocation\Domain\Enum\VehicleReviewSegment;
use App\Allocation\Domain\Enum\VehicleStatus;
use App\Allocation\UI\Http\Controller\Review\FreeTextReviewScope;
use App\Allocation\UI\Http\DTO\VehicleReviewWorklistQueryDTO;
use App\Shared\UI\Http\Query\MapFilterQuery;
use App\User\Domain\Entity\User;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\Pagination\PaginatorInterface;

#[IsGranted(VehicleReviewAttribute::VIEW)]
final class VehicleReviewWorklistController extends AbstractController
{
    public function __construct(
        private readonly VehicleReviewReaderInterface $query,
        private readonly FreeTextReviewScope $scope,
        private readonly TranslatorInterface $translator,
        private readonly PaginatorInterface $paginator,
    ) {
    }

    #[Route('/tools/vehicle-review', name: 'app_tools_vehicle_review', methods: ['GET'])]
    public function __invoke(
        #[CurrentUser] User $user,
        #[MapFilterQuery] VehicleReviewWorklistQueryDTO $query = new VehicleReviewWorklistQueryDTO(),
    ): Response {
        $hospitalIds = $this->scope->hospitalIds($user);
        $paginator = $this->paginator
            ->query($this->query->worklist($query->segment, $query->search, $query->sortBy, $query->orderBy, $hospitalIds))
            ->perPage(max(1, $query->limit))
            ->paginate($query->page);

        $counts = $this->query->countsByStatus($hospitalIds);
        $listQueryParams = array_filter([
            'search' => $query->search,
            'sortBy' => 'occurrences' !== $query->sortBy ? $query->sortBy : null,
            'orderBy' => 'desc' !== $query->orderBy ? $query->orderBy : null,
        ], static fn (?string $value): bool => null !== $value && '' !== $value);

        $segmentTabs = [];
        foreach (VehicleReviewSegment::cases() as $segment) {
            $segmentTabs[] = [
                'name' => sprintf(
                    '%s (%d)',
                    $this->translator->trans('vehicle.review.segment.'.$segment->value, [], 'allocation'),
                    $counts[$segment->status()->value] ?? 0,
                ),
                'path' => $this->generateUrl('app_tools_vehicle_review', [...$listQueryParams, 'segment' => $segment->value]),
                'active' => $segment === $query->segment,
            ];
        }

        $decided = ($counts[VehicleStatus::CONFIRMED->value] ?? 0) + ($counts[VehicleStatus::REJECTED->value] ?? 0);

        return $this->render('@Allocation/vehicles/review_worklist.html.twig', [
            'paginator' => $paginator,
            'results' => $paginator->getItems(),
            'num_results' => $paginator->getTotalItems() ?? 0,
            'query' => $query,
            'segment_tabs' => $segmentTabs,
            'progress' => ['decided' => $decided, 'total' => $decided + ($counts[VehicleStatus::PROPOSED->value] ?? 0)],
        ]);
    }
}
