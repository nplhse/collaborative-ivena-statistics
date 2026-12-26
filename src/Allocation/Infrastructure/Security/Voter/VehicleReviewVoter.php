<?php

declare(strict_types=1);

namespace App\Allocation\Infrastructure\Security\Voter;

use App\Allocation\Application\Contracts\OwnedHospitalsReaderInterface;
use App\Allocation\Application\Contracts\VehicleReviewReaderInterface;
use App\Allocation\Application\Security\VehicleReviewAttribute;
use App\Allocation\Domain\Entity\Vehicle;
use App\Allocation\Domain\Enum\VehicleStatus;
use App\User\Domain\Entity\User;
use App\User\Domain\Security\UserRole;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;

/**
 * Vehicle review (ADR 054): administrators and owners of a hospital see the tool. An owner decides an open spelling
 * that occurs in the allocations of a hospital they own; administrators decide every open spelling. Corrections of
 * decided spellings and aliases are for administrators only.
 *
 * @extends Voter<string, Vehicle|null>
 */
final class VehicleReviewVoter extends Voter
{
    public function __construct(
        private readonly RoleHierarchyInterface $roleHierarchy,
        private readonly VehicleReviewReaderInterface $query,
        private readonly OwnedHospitalsReaderInterface $ownedHospitals,
    ) {
    }

    #[\Override]
    protected function supports(string $attribute, mixed $subject): bool
    {
        return match ($attribute) {
            VehicleReviewAttribute::VIEW => null === $subject,
            VehicleReviewAttribute::DECIDE, VehicleReviewAttribute::CORRECT => $subject instanceof Vehicle,
            default => false,
        };
    }

    #[\Override]
    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();
        $userId = $user instanceof User ? $user->getId() : null;
        if (null === $userId) {
            return false;
        }

        if (VehicleReviewAttribute::DECIDE === $attribute && (!$subject instanceof Vehicle || VehicleStatus::PROPOSED !== $subject->getStatus() || $subject->getAliasOf() instanceof Vehicle)) {
            return false;
        }

        if ($this->isAdministrator($token)) {
            return true;
        }

        if (VehicleReviewAttribute::CORRECT === $attribute) {
            return false;
        }

        if (VehicleReviewAttribute::VIEW === $attribute) {
            // The user's own hospitals are loaded once per request and shared by the tool cards of all reviews.
            return $user instanceof User && !$user->getHospitals()->isEmpty();
        }

        $ownedHospitalIds = $this->ownedHospitals->ownedHospitalIds($userId);

        $vehicleId = $subject instanceof Vehicle ? $subject->getId() : null;

        return null !== $vehicleId && $this->query->hasLinksInHospitals($vehicleId, $ownedHospitalIds);
    }

    private function isAdministrator(TokenInterface $token): bool
    {
        return \in_array(UserRole::ADMIN, $this->roleHierarchy->getReachableRoleNames($token->getRoleNames()), true);
    }
}
