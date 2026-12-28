<?php

declare(strict_types=1);

namespace App\Allocation\UI\CaseFile;

use App\Allocation\Application\Security\VehicleReviewAttribute;
use App\Allocation\Domain\Entity\Allocation;
use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Enum\Pathogen;
use App\Allocation\Domain\Enum\VehicleStatus;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * Facts of the free text for the case file (ADR 054): the vehicles go to the transport card, the pathogens under
 * "Infectious?", the referring hospitals next to the secondary transport. Everyone who may open the case file sees
 * its own hospitals' allocations (ADR 044), so it shows exact call signs; the free text itself is never shown.
 * Rejected spellings are left out, an alias shows the spelling it points to, and a referring term counts only once it
 * resolves to a catalog hospital.
 */
final readonly class FreeTextCaseFacts
{
    public function __construct(
        private AuthorizationCheckerInterface $authorizationChecker,
    ) {
    }

    /**
     * @return array{vehicles: list<array{call_sign: string, type: string, dispatch_area: ?string, status: string, review_id: ?int}>, pathogens: list<string>, unknown_pathogen: bool, referring_hospitals: list<string>}
     */
    public function forAllocation(Allocation $allocation): array
    {
        return [
            'vehicles' => $this->vehicles($allocation),
            'pathogens' => $this->pathogens($allocation),
            'unknown_pathogen' => true === $allocation->isFreeTextUnknownPathogen(),
            'referring_hospitals' => $this->referringHospitals($allocation),
        ];
    }

    /**
     * @return list<array{call_sign: string, type: string, dispatch_area: ?string, status: string, review_id: ?int}>
     */
    private function vehicles(Allocation $allocation): array
    {
        $rows = [];
        foreach ($allocation->getVehicles() as $link) {
            $named = $link->getVehicle();
            $vehicle = $named->getAliasOf() ?? $named;
            if (VehicleStatus::REJECTED === $vehicle->getStatus()) {
                continue;
            }

            $rows[] = [
                'call_sign' => trim(($vehicle->getRegionCode() ?? '').' '.$vehicle->getCallSign()),
                'type' => $vehicle->getType()->value,
                'dispatch_area' => $vehicle->getDispatchArea()?->getName(),
                'status' => $vehicle->getStatus()->value,
                // Open spellings link to their review for those who may decide them.
                'review_id' => $this->authorizationChecker->isGranted(VehicleReviewAttribute::DECIDE, $vehicle) ? $vehicle->getId() : null,
            ];
        }

        return $rows;
    }

    /**
     * @return list<string> pathogen codes of the positive list, in the stored order
     */
    private function pathogens(Allocation $allocation): array
    {
        return array_values(array_filter(
            $allocation->getFreeTextPathogens() ?? [],
            static fn (string $code): bool => Pathogen::tryFrom($code) instanceof Pathogen,
        ));
    }

    /**
     * @return list<string> names of the catalog hospitals the referring terms resolve to, without duplicates
     */
    private function referringHospitals(Allocation $allocation): array
    {
        $names = [];
        foreach ($allocation->getReferringTerms() as $link) {
            $hospital = $link->getResolvedHospital();
            if ($hospital instanceof Hospital) {
                $names[(int) $hospital->getId()] = (string) $hospital->getName();
            }
        }

        return array_values($names);
    }
}
