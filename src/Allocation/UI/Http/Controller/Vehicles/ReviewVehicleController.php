<?php

declare(strict_types=1);

namespace App\Allocation\UI\Http\Controller\Vehicles;

use App\Allocation\Application\Contracts\DispatchAreaLookupInterface;
use App\Allocation\Application\Contracts\VehicleReviewReaderInterface;
use App\Allocation\Application\FreeText\Review\VehicleReviewService;
use App\Allocation\Application\FreeText\Review\VehicleTypeProposal;
use App\Allocation\Application\Security\VehicleReviewAttribute;
use App\Allocation\Domain\Entity\DispatchArea;
use App\Allocation\Domain\Entity\Vehicle;
use App\Allocation\Domain\Enum\VehicleStatus;
use App\Allocation\Domain\Enum\VehicleType;
use App\Allocation\UI\Form\VehicleReviewType;
use App\User\Domain\Entity\User;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\ClickableInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Decision page of the vehicle review (ADR 054), in the layout shared by the review tools (#1402): the spelling with
 * its context on the left, dispatch area candidates on the right, the action bar below.
 */
#[IsGranted(VehicleReviewAttribute::VIEW)]
final class ReviewVehicleController extends AbstractController
{
    public function __construct(
        private readonly VehicleReviewReaderInterface $query,
        private readonly VehicleReviewScope $scope,
        private readonly VehicleReviewService $reviewService,
        private readonly DispatchAreaLookupInterface $dispatchAreaRepository,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route('/tools/vehicle-review/{id}', name: 'app_tools_vehicle_review_item', requirements: ['id' => Requirement::DIGITS], methods: ['GET', 'POST'])]
    public function __invoke(Vehicle $vehicle, #[CurrentUser] User $user, Request $request): Response
    {
        $hospitalIds = $this->scope->hospitalIds($user);
        $vehicleId = (int) $vehicle->getId();
        $occurrences = $this->query->occurrences($vehicleId, $hospitalIds);
        if (0 === $occurrences) {
            throw $this->createNotFoundException();
        }

        $search = $this->searchOf($request);
        $prefixCounts = $this->query->prefixCounts($vehicleId, $hospitalIds);
        $allocationAreas = $this->query->allocationDispatchAreas($vehicleId, $hospitalIds);
        $regionCode = $vehicle->getRegionCode();
        $codeAreas = null === $regionCode ? [] : $this->query->confirmedDispatchAreasOfCode($regionCode);
        $candidates = $this->candidates($codeAreas, $allocationAreas);

        $form = $this->createForm(VehicleReviewType::class, [
            'type' => VehicleStatus::PROPOSED === $vehicle->getStatus()
                ? VehicleTypeProposal::propose(array_filter($prefixCounts, static fn (string $prefix): bool => '' !== $prefix, \ARRAY_FILTER_USE_KEY), $vehicle->getType())
                : $vehicle->getType(),
            'dispatchArea' => $vehicle->getDispatchArea() ?? $this->firstCandidate($regionCode, $candidates),
            'applyToCode' => false,
        ], ['has_region_code' => null !== $regionCode]);
        $form->handleRequest($request);

        $isOpen = VehicleStatus::PROPOSED === $vehicle->getStatus();
        $editAttribute = $isOpen ? VehicleReviewAttribute::DECIDE : VehicleReviewAttribute::CORRECT;
        $isAlias = $vehicle->getAliasOf() instanceof Vehicle;

        if ($form->isSubmitted()) {
            if ($isAlias) {
                throw $this->createAccessDeniedException();
            }
            $this->denyAccessUnlessGranted($editAttribute, $vehicle);

            if ($form->isValid()) {
                return $isOpen ? $this->decide($form, $vehicle, $hospitalIds, $search) : $this->correct($form, $vehicle, $search);
            }
        }

        $canCorrect = $this->isGranted(VehicleReviewAttribute::CORRECT, $vehicle);

        return $this->render('@Allocation/vehicles/review_vehicle.html.twig', [
            'vehicle' => $vehicle,
            'spelling' => $this->label($vehicle),
            'form' => $form->createView(),
            'search' => $search,
            'occurrences' => $occurrences,
            'prefix_counts' => $prefixCounts,
            'allocation_areas' => $allocationAreas,
            'candidates' => $candidates,
            'code_conflict' => \count($codeAreas) > 1 ? $codeAreas : [],
            'open_without_area_of_code' => $isOpen ? \count($this->bulkIds($vehicle, $hospitalIds)) : 0,
            'sample_allocations' => $this->query->sampleAllocations($vehicleId, $hospitalIds),
            'can_decide' => !$isAlias && $this->isGranted($editAttribute, $vehicle),
            'can_correct' => $canCorrect,
            'aliases' => $canCorrect ? $this->query->aliasesOf($vehicleId) : [],
            'merge_candidates' => $canCorrect && !$isAlias ? $this->query->mergeCandidates($vehicleId) : [],
        ]);
    }

    #[Route('/tools/vehicle-review/{id}/skip', name: 'app_tools_vehicle_review_skip', requirements: ['id' => Requirement::DIGITS], methods: ['GET'])]
    public function skip(Vehicle $vehicle, #[CurrentUser] User $user, Request $request): RedirectResponse
    {
        return $this->redirectToNext($this->scope->hospitalIds($user), $this->searchOf($request), $vehicle->getId());
    }

    #[Route('/tools/vehicle-review/start', name: 'app_tools_vehicle_review_start', methods: ['GET'])]
    public function start(#[CurrentUser] User $user): RedirectResponse
    {
        return $this->redirectToNext($this->scope->hospitalIds($user), null, null);
    }

    /**
     * @param FormInterface<array{type: VehicleType, dispatchArea: DispatchArea|null, applyToCode: bool}> $form
     * @param list<int>|null                                                                              $hospitalIds
     */
    private function decide(FormInterface $form, Vehicle $vehicle, ?array $hospitalIds, ?string $search): RedirectResponse
    {
        if ($this->isClicked($form, 'reject')) {
            $this->reviewService->reject($vehicle);
            $this->addFlash('success', $this->translator->trans('flash.vehicle.review.rejected', ['call_sign' => $this->label($vehicle)], 'allocation'));

            return $this->redirectToNext($hospitalIds, $search, $vehicle->getId());
        }

        /** @var VehicleType $type */
        $type = $form->get('type')->getData();
        $dispatchArea = $form->get('dispatchArea')->getData();
        $dispatchArea = $dispatchArea instanceof DispatchArea ? $dispatchArea : null;
        $bulkIds = true === $form->get('applyToCode')->getData() ? $this->bulkIds($vehicle, $hospitalIds) : [];

        $applied = $this->reviewService->confirm($vehicle, $type, $dispatchArea, $bulkIds);
        $this->addFlash('success', $this->translator->trans('flash.vehicle.review.confirmed', ['call_sign' => $this->label($vehicle), 'applied' => $applied], 'allocation'));

        return $this->redirectToNext($hospitalIds, $search, $vehicle->getId());
    }

    /**
     * Change of a decided spelling by an administrator: reopen, reject, or confirm with type and dispatch area. The page
     * stays on the spelling.
     *
     * @param FormInterface<array{type: VehicleType, dispatchArea: DispatchArea|null, applyToCode: bool}> $form
     */
    private function correct(FormInterface $form, Vehicle $vehicle, ?string $search): RedirectResponse
    {
        if ($this->isClicked($form, 'reopen')) {
            $this->reviewService->reopen($vehicle);
            $this->addFlash('success', $this->translator->trans('flash.vehicle.review.reopened', ['call_sign' => $this->label($vehicle)], 'allocation'));
        } elseif ($this->isClicked($form, 'reject')) {
            $this->reviewService->reject($vehicle);
            $this->addFlash('success', $this->translator->trans('flash.vehicle.review.rejected', ['call_sign' => $this->label($vehicle)], 'allocation'));
        } else {
            /** @var VehicleType $type */
            $type = $form->get('type')->getData();
            $dispatchArea = $form->get('dispatchArea')->getData();
            $this->reviewService->confirm($vehicle, $type, $dispatchArea instanceof DispatchArea ? $dispatchArea : null);
            $this->addFlash('success', $this->translator->trans('flash.vehicle.review.corrected', ['call_sign' => $this->label($vehicle)], 'allocation'));
        }

        return $this->redirectToRoute('app_tools_vehicle_review_item', ['id' => $vehicle->getId(), 'search' => $search]);
    }

    /**
     * Other open spellings of the code without dispatch area that the bulk option fills: for owners only those in the
     * allocations of their own hospitals.
     *
     * @param list<int>|null $hospitalIds
     *
     * @return list<int>
     */
    private function bulkIds(Vehicle $vehicle, ?array $hospitalIds): array
    {
        $regionCode = $vehicle->getRegionCode();
        if (null === $regionCode) {
            return [];
        }

        return array_values(array_diff($this->query->openWithoutDispatchAreaOfCode($regionCode, $hospitalIds), [$vehicle->getId()]));
    }

    /**
     * @param list<int>|null $hospitalIds
     */
    private function redirectToNext(?array $hospitalIds, ?string $search, ?int $afterId): RedirectResponse
    {
        $next = $this->query->nextOpen($hospitalIds, $search, $afterId);
        if (null === $next) {
            $this->addFlash('info', $this->translator->trans('flash.vehicle.review.no_more_open', [], 'allocation'));

            return $this->redirectToRoute('app_tools_vehicle_review', array_filter(['search' => $search]));
        }

        return $this->redirectToRoute('app_tools_vehicle_review_item', array_filter(['id' => $next, 'search' => $search]));
    }

    /**
     * Dispatch areas to choose from: those of confirmed spellings with the same code first, then those of the
     * allocations that name the spelling.
     *
     * @param list<array{id: int, name: string, vehicles: int}>    $codeAreas
     * @param list<array{id: int, name: string, occurrences: int}> $allocationAreas
     *
     * @return list<array{id: int, name: string, vehicles: int, occurrences: int}>
     */
    private function candidates(array $codeAreas, array $allocationAreas): array
    {
        $candidates = [];
        foreach ($codeAreas as $area) {
            $candidates[$area['id']] = ['id' => $area['id'], 'name' => $area['name'], 'vehicles' => $area['vehicles'], 'occurrences' => 0];
        }
        foreach ($allocationAreas as $area) {
            $candidates[$area['id']] ??= ['id' => $area['id'], 'name' => $area['name'], 'vehicles' => 0, 'occurrences' => 0];
            $candidates[$area['id']]['occurrences'] = $area['occurrences'];
        }

        return array_values($candidates);
    }

    /**
     * @param list<array{id: int, name: string, vehicles: int, occurrences: int}> $candidates
     */
    private function firstCandidate(?string $regionCode, array $candidates): ?DispatchArea
    {
        if (null === $regionCode || [] === $candidates) {
            return null;
        }

        return $this->dispatchAreaRepository->findById($candidates[0]['id']);
    }

    private function label(Vehicle $vehicle): string
    {
        return trim(($vehicle->getRegionCode() ?? '').' '.$vehicle->getCallSign());
    }

    private function searchOf(Request $request): ?string
    {
        $search = trim($request->query->getString('search'));

        return '' === $search ? null : $search;
    }

    /**
     * @template TData
     *
     * @param FormInterface<TData> $form
     */
    private function isClicked(FormInterface $form, string $name): bool
    {
        $button = $form->get($name);

        return $button instanceof ClickableInterface && $button->isClicked();
    }
}
