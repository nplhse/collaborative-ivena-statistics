<?php

declare(strict_types=1);

namespace App\Encounter\UI\Access;

use App\Allocation\Application\Contracts\HospitalLookupInterface;
use App\Allocation\Domain\Entity\Hospital;
use App\Encounter\Application\Contract\EncounterAccessGrantRepositoryInterface;
use App\Encounter\Application\Contract\EncounterCaseHospitalsReaderInterface;
use App\Encounter\Application\Security\EncounterAttribute;
use App\Encounter\Application\Security\EncounterGrantSubject;
use App\Encounter\Contract\Access\EncounterAccessInterface;
use App\Encounter\Domain\Enum\EncounterGrantAction;
use App\User\Domain\Entity\User;
use App\User\Domain\Security\UserRole;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * EncounterAccessInterface through the Encounter voter. The hospital choice follows the grants as the voter does
 * for VIEW_CASES (grant action VIEW_CASES, also set by REVIEW, in a grant that applies to the plugin; every hospital
 * with encounters for ROLE_ADMIN); each page still checks the voter. The core reads the hospitals for any plugin for
 * the base data of encounters (hospitalsWithViewCasesOfAnyPlugin()).
 */
final readonly class EncounterAccess implements EncounterAccessInterface
{
    public function __construct(
        private Security $security,
        private HospitalLookupInterface $hospitalLookup,
        private EncounterAccessGrantRepositoryInterface $grants,
        private EncounterCaseHospitalsReaderInterface $hospitals,
    ) {
    }

    #[\Override]
    public function canViewCases(int $hospitalId, string $pluginKey): bool
    {
        $hospital = $this->hospitalLookup->findById($hospitalId);

        return $hospital instanceof Hospital && $this->security->isGranted(EncounterAttribute::VIEW_CASES, new EncounterGrantSubject($hospital, $pluginKey));
    }

    #[\Override]
    public function hospitalsWithViewCases(string $pluginKey): array
    {
        return $this->hospitals($pluginKey);
    }

    /**
     * @return list<array{id: int, name: string}>
     */
    public function hospitalsWithViewCasesOfAnyPlugin(): array
    {
        return $this->hospitals(null);
    }

    /**
     * @return list<array{id: int, name: string}>
     */
    private function hospitals(?string $pluginKey): array
    {
        $user = $this->security->getUser();
        if (!$user instanceof User) {
            return [];
        }

        if (!$this->security->isGranted(UserRole::ENCOUNTER_BETA)) {
            return [];
        }

        if ($this->security->isGranted(UserRole::ADMIN)) {
            return $this->hospitals->hospitals(null);
        }

        $ids = [];
        foreach ($this->grants->findForUser($user) as $grant) {
            if ((null === $pluginKey || $grant->appliesTo($pluginKey)) && $grant->allows(EncounterGrantAction::ViewCases)) {
                $ids[] = (int) $grant->getHospital()->getId();
            }
        }

        return $this->hospitals->hospitals(array_values(array_unique($ids)));
    }
}
