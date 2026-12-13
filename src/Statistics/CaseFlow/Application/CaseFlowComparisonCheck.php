<?php

declare(strict_types=1);

namespace App\Statistics\CaseFlow\Application;

use App\Statistics\Application\ComparisonPrivacyRule;
use App\Statistics\Application\Contract\HospitalAccessInterface;
use App\Statistics\CaseFlow\Application\DTO\CaseFlowCriteria;
use App\Statistics\CaseFlow\Infrastructure\Query\CaseFlowCasesPerHospitalQuery;
use App\Statistics\CaseFlow\Infrastructure\Query\CaseFlowDispatchAreaMatch;
use App\User\Domain\Entity\User;

/**
 * Comparison rule for the dispatch-area scope of Case Flow (#2516). The scope choice counts the hospitals that
 * received cases from the dispatch area, but this page shows two other populations: the related assignments (KPIs,
 * flow, destinations) and the catchment (map, segment profile), i.e. the cases of the hospitals located in the
 * dispatch area. Both must pass {@see ComparisonPrivacyRule} after period and drawer filter, otherwise the page and
 * its segment profile are withheld. Administrators are exempt; own hospitals are those with the Statistics
 * permission, as for {@see \App\Statistics\Application\ComparisonPrivacyGate}.
 */
final readonly class CaseFlowComparisonCheck
{
    public function __construct(
        private CaseFlowCasesPerHospitalQuery $casesPerHospitalQuery,
        private HospitalAccessInterface $hospitalAccess,
    ) {
    }

    public function isWithheld(?User $viewer, CaseFlowCriteria $criteria): bool
    {
        if (!$criteria->isDispatchAreaScope()) {
            return false;
        }

        if ($viewer instanceof User && $this->hospitalAccess->isAdminHospitalScopeUser($viewer)) {
            return false;
        }

        $ownHospitalIds = $viewer instanceof User ? $this->hospitalAccess->accessibleHospitalIds($viewer) : [];
        foreach ([CaseFlowDispatchAreaMatch::Related, CaseFlowDispatchAreaMatch::Catchment] as $match) {
            $casesByHospital = $this->casesPerHospitalQuery->fetch(
                $criteria->period->from,
                $criteria->period->toExclusive,
                $criteria->scope,
                $criteria->originStateId(),
                $criteria->drawerFilter,
                $match,
            );
            if (!ComparisonPrivacyRule::isShown($casesByHospital, $ownHospitalIds)) {
                return true;
            }
        }

        return false;
    }
}
