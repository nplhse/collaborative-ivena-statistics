<?php

declare(strict_types=1);

namespace App\Allocation\UI\Http\Controller\Referring;

use App\Allocation\Application\Contracts\ReferringReviewReaderInterface;
use App\User\Domain\Entity\User;
use App\User\Domain\Security\UserRole;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * Hospitals whose allocations the referring hospital review counts for the viewer (ADR 054): all for administrators
 * (null), otherwise the hospitals they own.
 */
final readonly class ReferringReviewScope
{
    public function __construct(
        private ReferringReviewReaderInterface $query,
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

        return null === $userId ? [] : $this->query->ownedHospitalIds($userId);
    }
}
