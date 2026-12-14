<?php

declare(strict_types=1);

namespace App\Statistics\Benchmarking\UI\Http\Controller;

use App\Allocation\Domain\Enum\HospitalPermission;
use App\Allocation\Infrastructure\Repository\HospitalRepository;
use App\Statistics\Application\Contract\HospitalAccessInterface;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\UI\Http\Controller\StatisticsPageQueryKeys;
use App\Statistics\UI\Http\Controller\StatisticsPageViewModel;
use App\Statistics\UI\Http\Controller\StatisticsPageViewModelBuilder;
use App\User\Domain\Entity\User;
use Symfony\Component\HttpFoundation\Request;

/**
 * Scope and period menus of the comparison side of the benchmark page: they write the comparison filter, and the
 * hospital scopes need the benchmarking permission.
 */
final readonly class BenchmarkComparisonPageViewModelFactory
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
        if ($user instanceof User && $this->hospitalAccess->canUseBenchmarkingScope($user)) {
            $hospitalScopesAllowed = true;
            $accessibleHospitals = $this->hospitalRepository->findAccessibleParticipatingHospitalSummaries($user, HospitalPermission::Benchmarking);
        }

        return $this->builder->build(
            $request,
            $routeName,
            $user,
            $filter,
            StatisticsPageQueryKeys::comparison(),
            $hospitalScopesAllowed,
            $accessibleHospitals,
        );
    }
}
