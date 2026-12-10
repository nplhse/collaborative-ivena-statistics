<?php

declare(strict_types=1);

namespace App\Allocation\Infrastructure\Security\Voter;

use App\Allocation\Application\Security\HospitalDataRemovalAttribute;
use App\Allocation\Application\Service\HospitalPermissionAccess;
use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Entity\HospitalDataRemovalRun;
use App\User\Domain\Entity\User;
use App\User\Domain\Security\UserRole;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;

/**
 * Who may remove a hospital's data and follow the removal (#1539); see HospitalDataRemovalAttribute.
 *
 * @extends Voter<string, Hospital|HospitalDataRemovalRun>
 *
 * @psalm-suppress UnusedClass Registered as a security voter; callers use HospitalDataRemovalAttribute.
 */
final class HospitalDataRemovalVoter extends Voter
{
    /** @psalm-suppress PossiblyUnusedMethod Wired by the container. */
    public function __construct(
        private readonly HospitalPermissionAccess $hospitalPermissionAccess,
        private readonly RoleHierarchyInterface $roleHierarchy,
    ) {
    }

    #[\Override]
    protected function supports(string $attribute, mixed $subject): bool
    {
        return (HospitalDataRemovalAttribute::REMOVE === $attribute && $subject instanceof Hospital)
            || (HospitalDataRemovalAttribute::VIEW_RUN === $attribute && $subject instanceof HospitalDataRemovalRun);
    }

    #[\Override]
    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();
        if (!$user instanceof User) {
            return false;
        }

        if ($subject instanceof Hospital) {
            return null !== $subject->getId() && $this->hospitalPermissionAccess->canEditHospital($user, $subject);
        }

        if (\in_array(UserRole::ADMIN, $this->roleHierarchy->getReachableRoleNames($token->getRoleNames()), true)) {
            return true;
        }

        $requesterId = $subject->getRequestedBy()?->getId();

        return null !== $requesterId && $requesterId === $user->getId();
    }
}
