<?php

declare(strict_types=1);

namespace App\Statistics\ClosureAnalytics\UI\Http\Controller;

use App\Statistics\ClosureAnalytics\Application\ClosureAnalyticsHospitalScope;
use App\Statistics\ClosureAnalytics\Application\DTO\ClosureAnalyticsCriteria;
use App\Statistics\ClosureAnalytics\Application\DTO\ClosureImportCoverage;
use App\Statistics\ClosureAnalytics\Infrastructure\Query\ClosureCoverageQuery;
use App\User\Domain\Entity\User;

final readonly class ClosureDataCoverageFactory
{
    public function __construct(
        private ClosureAnalyticsHospitalScope $hospitalScope,
        private ClosureCoverageQuery $coverage,
    ) {
    }

    /**
     * Import gaps only make sense for one hospital; the scope already respects access rights.
     *
     * @return array{allocations: ClosureImportCoverage, closures: ClosureImportCoverage}|null
     */
    public function create(?User $user, ClosureAnalyticsCriteria $criteria): ?array
    {
        $hospitalIds = $criteria->scope->hospitalIds ?? [];

        return 1 === \count($hospitalIds) && [] !== $this->hospitalScope->allowedHospitalIds($user)
            ? $this->coverage->imports($hospitalIds[0])
            : null;
    }
}
