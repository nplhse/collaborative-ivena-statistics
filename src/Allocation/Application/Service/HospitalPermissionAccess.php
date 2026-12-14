<?php

declare(strict_types=1);

namespace App\Allocation\Application\Service;

use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Enum\HospitalPermission;
use App\Allocation\Domain\HospitalPermissionMask;
use App\Allocation\Infrastructure\Repository\HospitalAccessGrantRepository;
use App\Allocation\Infrastructure\Repository\HospitalRepository;
use App\User\Domain\Entity\User;
use App\User\Domain\Security\UserRole;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Remembers the hospital ids per user and permission for the rest of the request (#1194): one Explorer Live action
 * asked about 45 times. `kernel.reset` clears the memo between requests and Messenger messages, and
 * {@see HospitalAccessChangeListener} clears it as soon as a flush changes a grant or a hospital.
 */
final class HospitalPermissionAccess implements ResetInterface
{
    /** @var array<string, list<int>> hospital ids by user id, administrator flag and permission */
    private array $hospitalIdsWithPermission = [];

    /** @psalm-suppress PossiblyUnusedMethod */
    public function __construct(
        private readonly HospitalRepository $hospitalRepository,
        private readonly HospitalAccessGrantRepository $hospitalAccessGrantRepository,
    ) {
    }

    #[\Override]
    public function reset(): void
    {
        $this->hospitalIdsWithPermission = [];
    }

    /**
     * Administrators hold every hospital permission and see all hospitals.
     */
    public function isAdministrator(User $user): bool
    {
        return \in_array(UserRole::ADMIN, $user->getRoles(), true);
    }

    public function hasPermission(User $user, int $hospitalId, HospitalPermission $permission): bool
    {
        if ($this->isAdministrator($user)) {
            return true;
        }

        $hospital = $this->hospitalRepository->findById($hospitalId);
        if (!$hospital instanceof Hospital) {
            return false;
        }

        if ($this->isOwner($user, $hospital)) {
            return true;
        }

        $grant = $this->hospitalAccessGrantRepository->findForUserAndHospital($user, $hospital);
        if (!$grant instanceof \App\Allocation\Domain\Entity\HospitalAccessGrant) {
            return false;
        }

        return HospitalPermissionMask::has($grant->getPermissions(), $permission);
    }

    /**
     * @return list<int>
     */
    public function resolveHospitalIdsWithPermission(User $user, HospitalPermission $permission): array
    {
        $userId = $user->getId();
        if (null === $userId) {
            return $this->queryHospitalIdsWithPermission($user, $permission);
        }

        // The administrator flag is part of the key: a role change within the request gives another answer.
        $key = $userId.'|'.($this->isAdministrator($user) ? 'admin' : 'user').'|'.$permission->value;

        return $this->hospitalIdsWithPermission[$key] ??= $this->queryHospitalIdsWithPermission($user, $permission);
    }

    /**
     * @return list<int>
     */
    private function queryHospitalIdsWithPermission(User $user, HospitalPermission $permission): array
    {
        /** @var list<int|string> $rawIds */
        $rawIds = $this->hospitalRepository
            ->getQueryBuilderForHospitalsWithPermission($user, $permission)
            ->select('h.id')
            ->getQuery()
            ->getSingleColumnResult();

        return array_map(static fn (int|string $id): int => (int) $id, $rawIds);
    }

    public function isOwner(User $user, Hospital $hospital): bool
    {
        $owner = $hospital->getOwner();
        if (!$owner instanceof User) {
            return false;
        }

        // Fail closed (#1870): two unsaved users both have the id null and must not count as the same person.
        $ownerId = $owner->getId();

        return null !== $ownerId && $ownerId === $user->getId();
    }

    public function canEditHospital(User $user, Hospital $hospital): bool
    {
        if (\in_array(UserRole::ADMIN, $user->getRoles(), true)) {
            return true;
        }

        return $this->isOwner($user, $hospital);
    }

    public function canManageAccessGrants(User $user, Hospital $hospital): bool
    {
        return $this->canEditHospital($user, $hospital);
    }
}
