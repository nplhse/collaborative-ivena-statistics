<?php

declare(strict_types=1);

namespace App\Allocation\UI\Http\Controller\Vehicles;

use App\Allocation\Application\Contracts\VehicleReviewReaderInterface;
use App\Allocation\Application\FreeText\Extraction\CallSignExtractor;
use App\Allocation\Application\FreeText\Review\VehicleReviewService;
use App\Allocation\Application\Security\VehicleReviewAttribute;
use App\Allocation\Domain\Entity\Vehicle;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Aliases in the vehicle review (ADR 054), for administrators: merge a spelling into a canonical one, or unlink an
 * alias again.
 */
final class VehicleAliasController extends AbstractController
{
    public function __construct(
        private readonly VehicleReviewReaderInterface $query,
        private readonly VehicleReviewService $reviewService,
        private readonly CallSignExtractor $extractor,
        private readonly TranslatorInterface $translator,
    ) {
    }

    /**
     * The target is a suggested spelling (`target`, an id) or a spelling typed as written, for example `MTK 3-83-1`
     * (`spelling`), which must name exactly one spelling.
     */
    #[Route('/tools/vehicle-review/{id}/merge', name: 'app_tools_vehicle_review_merge', requirements: ['id' => Requirement::DIGITS], methods: ['POST'])]
    public function merge(Vehicle $vehicle, Request $request): RedirectResponse
    {
        $this->denyAccessUnlessGranted(VehicleReviewAttribute::CORRECT, $vehicle);
        $payload = $request->getPayload();
        if (!$this->isCsrfTokenValid('vehicle_merge_'.(int) $vehicle->getId(), $payload->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }

        $target = $this->target($payload->getString('target'), $payload->getString('spelling'));
        if (!$target instanceof Vehicle) {
            $this->addFlash('danger', $this->translator->trans('flash.vehicle.review.merge_target_not_found', [], 'allocation'));

            return $this->toItem($vehicle);
        }

        try {
            $this->reviewService->merge($vehicle, $target);
        } catch (\DomainException) {
            $this->addFlash('danger', $this->translator->trans('flash.vehicle.review.merge_refused', [], 'allocation'));

            return $this->toItem($vehicle);
        }

        $canonical = $vehicle->getAliasOf() ?? $target;
        $this->addFlash('success', $this->translator->trans('flash.vehicle.review.merged', ['call_sign' => $this->label($vehicle), 'target' => $this->label($canonical)], 'allocation'));

        return $this->toItem($canonical);
    }

    #[Route('/tools/vehicle-review/{id}/unlink', name: 'app_tools_vehicle_review_unlink', requirements: ['id' => Requirement::DIGITS], methods: ['POST'])]
    public function unlink(Vehicle $vehicle, Request $request): RedirectResponse
    {
        $this->denyAccessUnlessGranted(VehicleReviewAttribute::CORRECT, $vehicle);
        if (!$this->isCsrfTokenValid('vehicle_unlink_'.(int) $vehicle->getId(), $request->getPayload()->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }

        $canonical = $vehicle->getAliasOf();
        if (!$canonical instanceof Vehicle) {
            return $this->toItem($vehicle);
        }

        $this->reviewService->unlink($vehicle);
        $this->addFlash('success', $this->translator->trans('flash.vehicle.review.unlinked', ['call_sign' => $this->label($vehicle)], 'allocation'));

        return $this->toItem($canonical);
    }

    private function target(string $targetId, string $spelling): ?Vehicle
    {
        if (ctype_digit($targetId)) {
            return $this->reviewService->find((int) $targetId);
        }

        $occurrence = $this->extractor->extract($spelling)[0] ?? null;
        if (null === $occurrence) {
            return null;
        }

        $ids = $this->query->findSpellings($occurrence->regionCode, $occurrence->callSign);

        return 1 === \count($ids) ? $this->reviewService->find($ids[0]) : null;
    }

    private function toItem(Vehicle $vehicle): RedirectResponse
    {
        return $this->redirectToRoute('app_tools_vehicle_review_item', ['id' => $vehicle->getId()]);
    }

    private function label(Vehicle $vehicle): string
    {
        return trim(($vehicle->getRegionCode() ?? '').' '.$vehicle->getCallSign());
    }
}
