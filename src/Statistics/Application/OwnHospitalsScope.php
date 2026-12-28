<?php

declare(strict_types=1);

namespace App\Statistics\Application;

use App\Statistics\Application\Contract\HospitalAccessInterface;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\DTO\StatisticsFilterScope;
use App\User\Domain\Entity\User;

/**
 * The hospitals of a scope that covers only the user's own hospitals, "my hospitals" or one hospital (ADR 059, policy
 * `OwnHospitals`).
 */
final readonly class OwnHospitalsScope
{
    public function __construct(
        private HospitalAccessInterface $hospitalAccess,
    ) {
    }

    /**
     * @return list<int> empty for every other scope and for a hospital the user may not select
     */
    public function hospitalIds(User $user, StatisticsFilter $filter): array
    {
        return match ($filter->scope) {
            StatisticsFilterScope::Hospital => null !== $filter->hospitalId && $this->hospitalAccess->canSelectHospitalScope($user, $filter->hospitalId)
                ? [$filter->hospitalId]
                : [],
            StatisticsFilterScope::MyHospitals => $this->hospitalAccess->canUseMyHospitalsScope($user)
                ? $this->hospitalAccess->accessibleHospitalIds($user)
                : [],
            default => [],
        };
    }
}
