<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Support;

use App\Statistics\Application\Contract\HospitalAccessInterface;
use App\User\Domain\Entity\User;

/**
 * Hospital access of a user who may see no hospital at all.
 */
final readonly class DenyingHospitalScopeAccess implements HospitalAccessInterface
{
    #[\Override]
    public function isAdminHospitalScopeUser(User $user): bool
    {
        return false;
    }

    #[\Override]
    public function isParticipant(User $user): bool
    {
        return false;
    }

    #[\Override]
    public function canUseMyHospitalsScope(User $user): bool
    {
        return false;
    }

    #[\Override]
    public function canUseBenchmarkingScope(User $user): bool
    {
        return false;
    }

    #[\Override]
    public function canSelectHospitalScope(User $user, int $hospitalId): bool
    {
        return false;
    }

    #[\Override]
    public function countAccessibleHospitals(User $user): int
    {
        return 0;
    }

    #[\Override]
    public function accessibleHospitalIds(User $user): array
    {
        return [];
    }

    #[\Override]
    public function benchmarkingHospitalIds(User $user): array
    {
        return [];
    }
}
