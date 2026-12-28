<?php

declare(strict_types=1);

namespace App\Statistics\UI\Http\Controller;

use App\Allocation\Infrastructure\Repository\HospitalRepository;
use App\Statistics\Application\Contract\HospitalAccessInterface;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\User\Domain\Entity\User;
use Symfony\Component\HttpFoundation\Request;

/**
 * Scope and period menus of the statistics pages: they write the primary filter, and the hospital scopes need the
 * permission of the filter.
 */
final readonly class StatisticsPageViewModelFactory
{
    public function __construct(
        private HospitalRepository $hospitalRepository,
        private HospitalAccessInterface $hospitalAccess,
        private StatisticsPageViewModelBuilder $builder,
    ) {
    }

    public function create(Request $request, string $routeName, ?User $user, StatisticsFilter $filter): StatisticsPageViewModel
    {
        $hospitalScopesAllowed = false;
        $accessibleHospitals = [];
        if ($user instanceof User && $this->hospitalAccess->canUseMyHospitalsScope($user, $filter->hospitalPermission)) {
            $hospitalScopesAllowed = true;
            $accessibleHospitals = $this->hospitalRepository->findAccessibleParticipatingHospitalSummaries($user, $filter->hospitalPermission);
        }

        return $this->builder->build(
            $request,
            $routeName,
            $user,
            $filter,
            StatisticsPageQueryKeys::primary(),
            $hospitalScopesAllowed,
            $accessibleHospitals,
        );
    }
}
