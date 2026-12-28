<?php

declare(strict_types=1);

namespace App\Allocation\Infrastructure\Security\Voter;

use App\Allocation\Application\Contracts\OwnedHospitalsReaderInterface;
use App\Allocation\Application\Contracts\ReferringReviewReaderInterface;
use App\Allocation\Application\Security\ReferringReviewAttribute;
use App\Allocation\Domain\Entity\ReferringTerm;
use App\User\Domain\Entity\User;
use App\User\Domain\Security\UserRole;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;

/**
 * Referring hospital review (ADR 054, section 7): administrators and owners of a hospital see the tool. An owner
 * decides an open term that occurs in the allocations of a hospital they own; administrators decide every open term
 * and change or reopen decided ones.
 *
 * @extends Voter<string, ReferringTerm|null>
 */
final class ReferringReviewVoter extends Voter
{
    public function __construct(
        private readonly RoleHierarchyInterface $roleHierarchy,
        private readonly ReferringReviewReaderInterface $query,
        private readonly OwnedHospitalsReaderInterface $ownedHospitals,
    ) {
    }

    #[\Override]
    protected function supports(string $attribute, mixed $subject): bool
    {
        return match ($attribute) {
            ReferringReviewAttribute::VIEW => null === $subject,
            ReferringReviewAttribute::DECIDE, ReferringReviewAttribute::CORRECT => $subject instanceof ReferringTerm,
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

        if (ReferringReviewAttribute::DECIDE === $attribute && (!$subject instanceof ReferringTerm || $subject->getDecision() instanceof \App\Allocation\Domain\Enum\ReferringTermDecision)) {
            return false;
        }

        if ($this->isAdministrator($token)) {
            return true;
        }

        if (ReferringReviewAttribute::CORRECT === $attribute) {
            return false;
        }

        if (ReferringReviewAttribute::VIEW === $attribute) {
            // The user's own hospitals are loaded once per request and shared by the tool cards of all reviews.
            return $user instanceof User && !$user->getHospitals()->isEmpty();
        }

        $ownedHospitalIds = $this->ownedHospitals->ownedHospitalIds($userId);

        $termId = $subject instanceof ReferringTerm ? $subject->getId() : null;

        return null !== $termId && $this->query->hasLinksInHospitals($termId, $ownedHospitalIds);
    }

    private function isAdministrator(TokenInterface $token): bool
    {
        return \in_array(UserRole::ADMIN, $this->roleHierarchy->getReachableRoleNames($token->getRoleNames()), true);
    }
}
