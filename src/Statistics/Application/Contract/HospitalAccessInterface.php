<?php

declare(strict_types=1);

namespace App\Statistics\Application\Contract;

use App\Allocation\Domain\Enum\HospitalPermission;
use App\User\Domain\Entity\User;

interface HospitalAccessInterface
{
    public function isAdminHospitalScopeUser(User $user): bool;

    /** Whether the user holds ROLE_PARTICIPANT through the role hierarchy, as administrators do. */
    public function isParticipant(User $user): bool;

    public function canUseMyHospitalsScope(User $user, HospitalPermission $permission = HospitalPermission::Statistics): bool;

    public function canUseBenchmarkingScope(User $user): bool;

    public function canSelectHospitalScope(User $user, int $hospitalId, HospitalPermission $permission = HospitalPermission::Statistics): bool;

    public function countAccessibleHospitals(User $user): int;

    /**
     * @return list<int>
     */
    public function accessibleHospitalIds(User $user, HospitalPermission $permission = HospitalPermission::Statistics): array;

    /**
     * @return list<int>
     */
    public function benchmarkingHospitalIds(User $user): array;
}
