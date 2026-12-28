<?php

declare(strict_types=1);

namespace App\Encounter\Infrastructure\Security;

use App\Allocation\Domain\Entity\Hospital;
use App\Encounter\Application\Security\EncounterAttribute;
use App\Encounter\Application\Security\EncounterGrantSubject;
use App\Statistics\Application\Contract\PluginAggregateAccessInterface;
use App\User\Domain\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Security\Core\Authorization\UserAuthorizationCheckerInterface;

/**
 * Answers the Statistics question with the encounter voter: `ENCOUNTER_VIEW_AGGREGATES` for the plugin at each
 * hospital (ADR 059).
 */
final readonly class EncounterPluginAggregateAccess implements PluginAggregateAccessInterface
{
    public function __construct(
        private UserAuthorizationCheckerInterface $authorizationChecker,
        private EntityManagerInterface $entityManager,
    ) {
    }

    #[\Override]
    public function canViewAggregates(User $user, string $pluginKey, array $hospitalIds): bool
    {
        if ([] === $hospitalIds) {
            return false;
        }

        foreach ($hospitalIds as $hospitalId) {
            $hospital = $this->entityManager->getReference(Hospital::class, $hospitalId);
            if (!$hospital instanceof Hospital || !$this->authorizationChecker->isGrantedForUser($user, EncounterAttribute::VIEW_AGGREGATES, new EncounterGrantSubject($hospital, $pluginKey))) {
                return false;
            }
        }

        return true;
    }
}
