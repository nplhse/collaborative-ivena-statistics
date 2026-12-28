<?php

declare(strict_types=1);

namespace App\Statistics\Infrastructure\Adapter;

use App\Allocation\Application\Service\HospitalPermissionAccess;
use App\Allocation\Domain\Enum\HospitalPermission;
use App\Allocation\Infrastructure\Repository\HospitalRepository;
use App\Statistics\Application\Contract\HospitalAccessInterface;
use App\User\Domain\Entity\User;
use App\User\Domain\Security\UserRole;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;

#[AsAlias(HospitalAccessInterface::class)]
final readonly class DoctrineHospitalAccess implements HospitalAccessInterface
{
    public function __construct(
        private HospitalRepository $hospitalRepository,
        private HospitalPermissionAccess $hospitalPermissionAccess,
        private RoleHierarchyInterface $roleHierarchy,
    ) {
    }

    #[\Override]
    public function isAdminHospitalScopeUser(User $user): bool
    {
        return $this->hasRole($user, UserRole::ADMIN);
    }

    #[\Override]
    public function isParticipant(User $user): bool
    {
        return $this->hasRole($user, UserRole::PARTICIPANT);
    }

    #[\Override]
    public function canUseMyHospitalsScope(User $user, HospitalPermission $permission = HospitalPermission::Statistics): bool
    {
        if ($this->isAdminHospitalScopeUser($user)) {
            return true;
        }

        if (!$this->isParticipant($user)) {
            return false;
        }

        return [] !== $this->accessibleHospitalIds($user, $permission);
    }

    #[\Override]
    public function canUseBenchmarkingScope(User $user): bool
    {
        return $this->canUseMyHospitalsScope($user, HospitalPermission::Benchmarking);
    }

    #[\Override]
    public function canSelectHospitalScope(User $user, int $hospitalId, HospitalPermission $permission = HospitalPermission::Statistics): bool
    {
        return \in_array($hospitalId, $this->accessibleHospitalIds($user, $permission), true);
    }

    #[\Override]
    public function countAccessibleHospitals(User $user): int
    {
        if ($this->isAdminHospitalScopeUser($user)) {
            return $this->hospitalRepository->countAccessibleHospitals($user);
        }

        return \count($this->accessibleHospitalIds($user));
    }

    #[\Override]
    public function accessibleHospitalIds(User $user, HospitalPermission $permission = HospitalPermission::Statistics): array
    {
        return $this->hospitalPermissionAccess->resolveHospitalIdsWithPermission($user, $permission);
    }

    #[\Override]
    public function benchmarkingHospitalIds(User $user): array
    {
        return $this->accessibleHospitalIds($user, HospitalPermission::Benchmarking);
    }

    private function hasRole(User $user, string $role): bool
    {
        return \in_array($role, $this->roleHierarchy->getReachableRoleNames($user->getRoles()), true);
    }
}
