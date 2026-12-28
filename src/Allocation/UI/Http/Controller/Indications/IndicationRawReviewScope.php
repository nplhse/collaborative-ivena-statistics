<?php

declare(strict_types=1);

namespace App\Allocation\UI\Http\Controller\Indications;

use App\Allocation\Application\Service\HospitalPermissionAccess;
use App\Allocation\Domain\Enum\HospitalPermission;
use App\User\Domain\Entity\User;

/**
 * The hospitals whose allocations a user sees as samples of a raw indication. The samples link to Explore, which
 * shows only the viewer's own hospitals (#1566).
 */
final readonly class IndicationRawReviewScope
{
    public function __construct(
        private HospitalPermissionAccess $hospitalPermissionAccess,
    ) {
    }

    /**
     * @return list<int>|null null = all hospitals
     */
    public function sampleHospitalIds(User $user): ?array
    {
        if ($this->hospitalPermissionAccess->isAdministrator($user)) {
            return null;
        }

        return $this->hospitalPermissionAccess->resolveHospitalIdsWithPermission($user, HospitalPermission::View);
    }
}
