<?php

declare(strict_types=1);

namespace App\Statistics\ClosedDepartmentAssignments\Application;

use App\Statistics\Application\ComparisonPrivacyGate;
use App\Statistics\Application\DTO\StatisticsDrawerFilter;
use App\Statistics\ClosedDepartmentAssignments\Application\DTO\ClosedDepartmentAssignmentsCriteria;
use App\User\Domain\Entity\User;

/**
 * Comparison rule for the closed-department assignments page and its frames (#1857). The page shows figures over the
 * assignments to closed departments and, for shares and the closed-versus-regular details, over all assignments in
 * scope; both populations must pass the rule.
 */
final readonly class ClosedDepartmentComparisonCheck
{
    public function __construct(
        private ComparisonPrivacyGate $comparisonPrivacyGate,
    ) {
    }

    public function isWithheld(?User $viewer, ClosedDepartmentAssignmentsCriteria $criteria): bool
    {
        return $this->comparisonPrivacyGate->isWithheld(
            $viewer,
            $criteria->scope,
            $criteria->period,
            new StatisticsDrawerFilter(departmentWasClosed: true),
        ) || $this->comparisonPrivacyGate->isWithheld($viewer, $criteria->scope, $criteria->period);
    }
}
