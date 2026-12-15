<?php

declare(strict_types=1);

namespace App\Statistics\CaseFlow\Application;

use App\Statistics\Application\ComparisonPrivacyRule;
use App\Statistics\Application\Contract\HospitalAccessInterface;
use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\Statistics\CaseFlow\Application\DTO\CaseFlowCriteria;
use App\Statistics\CaseFlow\Infrastructure\Query\CaseFlowCasesPerHospitalQuery;
use App\Statistics\CaseFlow\Infrastructure\Query\CaseFlowDispatchAreaMatch;
use App\User\Domain\Entity\User;

/**
 * Comparison rule for Case Flow (#2516, #2529): the population the page shows in its scope must pass
 * {@see ComparisonPrivacyRule} after period and drawer filter, otherwise the page and its segment profile are
 * withheld. Case Flow reads its own populations ({@see CaseFlowCasesPerHospitalQuery}): `state` selects the origin
 * state, and a dispatch area shows two populations, the related assignments (KPIs, flow, destinations) and the
 * catchment (map, segment profile), i.e. the cases of the hospitals located in the dispatch area; both are checked.
 * As with {@see \App\Statistics\Application\ComparisonPrivacyGate}, a population of own hospitals only (single own
 * hospital, my hospitals) always passes, administrators are exempt, and own hospitals are those with the Statistics
 * permission.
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
        if ($viewer instanceof User && $this->hospitalAccess->isAdminHospitalScopeUser($viewer)) {
            return false;
        }

        $ownHospitalIds = $viewer instanceof User ? $this->hospitalAccess->accessibleHospitalIds($viewer) : [];
        // Without a dispatch area the match does not change the population, so one read is enough.
        $matches = $criteria->isDispatchAreaScope()
            ? [CaseFlowDispatchAreaMatch::Related, CaseFlowDispatchAreaMatch::Catchment]
            : [CaseFlowDispatchAreaMatch::Related];
        foreach ($matches as $match) {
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

    /**
     * The public baseline (#2541) is a population of its own: all cases of the period, without the page's scope and
     * drawer filter, as in {@see \App\Statistics\CaseFlow\Infrastructure\Query\CaseFlowBaselineQuery}.
     *
     * @param list<int>|null $ownHospitalIds the viewer's own hospitals, null for administrators
     */
    public function isPublicBaselineWithheld(StatisticsPeriodBounds $period, ?array $ownHospitalIds): bool
    {
        if (null === $ownHospitalIds) {
            return false;
        }

        $casesByHospital = $this->casesPerHospitalQuery->fetch(
            $period->from,
            $period->toExclusive,
            StatisticsScopeCriteria::public(),
            null,
            null,
            CaseFlowDispatchAreaMatch::Related,
        );

        return !ComparisonPrivacyRule::isShown($casesByHospital, $ownHospitalIds);
    }
}
