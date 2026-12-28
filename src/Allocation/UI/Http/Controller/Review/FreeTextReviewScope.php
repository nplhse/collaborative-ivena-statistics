<?php

declare(strict_types=1);

namespace App\Allocation\UI\Http\Controller\Review;

use App\Allocation\Application\Contracts\OwnedHospitalsReaderInterface;
use App\User\Domain\Entity\User;
use App\User\Domain\Security\UserRole;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * Hospitals whose allocations the vehicle review and the referring hospital review count for the viewer (ADR 054): all
 * for administrators (null), otherwise the hospitals they own.
 */
final readonly class FreeTextReviewScope
{
    public function __construct(
        private OwnedHospitalsReaderInterface $ownedHospitals,
        private AuthorizationCheckerInterface $authorizationChecker,
    ) {
    }

    /**
     * @return list<int>|null
     */
    public function hospitalIds(User $user): ?array
    {
        if ($this->authorizationChecker->isGranted(UserRole::ADMIN)) {
            return null;
        }

        $userId = $user->getId();

        return null === $userId ? [] : $this->ownedHospitals->ownedHospitalIds($userId);
    }
}
