<?php

declare(strict_types=1);

namespace App\User\Application\Explore;

use App\User\Domain\Entity\User;
use App\User\Domain\Security\UserRole;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;

/**
 * Public role badges in Explore. They show the effective roles (role hierarchy from `security.yaml`), so an
 * administrator without a stored `ROLE_PARTICIPANT` counts as a participant, like in the role filter (#1821, #1812).
 */
final readonly class UserPublicRoleResolver
{
    /** @psalm-suppress PossiblyUnusedMethod Wired by Symfony DI. */
    public function __construct(
        private RoleHierarchyInterface $roleHierarchy,
    ) {
    }

    public function isAdmin(User $user): bool
    {
        return $this->hasRole($user, UserRole::ADMIN);
    }

    public function isParticipant(User $user): bool
    {
        return $this->hasRole($user, UserRole::PARTICIPANT);
    }

    public function isBoardMember(User $user): bool
    {
        return $this->hasRole($user, UserRole::BOARD_MEMBER);
    }

    public function isUserOnly(User $user): bool
    {
        return !$this->isAdmin($user) && !$this->isParticipant($user) && !$this->isBoardMember($user);
    }

    private function hasRole(User $user, string $role): bool
    {
        return \in_array($role, $this->roleHierarchy->getReachableRoleNames($user->getRoles()), true);
    }
}
