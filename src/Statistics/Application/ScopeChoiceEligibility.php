<?php

declare(strict_types=1);

namespace App\Statistics\Application;

use App\Statistics\Application\Cohort\HospitalCohortKey;
use App\Statistics\Application\Cohort\HospitalCohortResolver;
use App\Statistics\Application\Contract\HospitalAccessInterface;
use App\Statistics\Application\Contract\ScopeCasesPerHospitalReaderInterface;
use App\User\Domain\Entity\User;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Which states, dispatch areas and cohorts a viewer may choose as scope (#1857): a scope is blocked when its cases of
 * the last 12 months fail {@see ComparisonPrivacyRule} for this viewer. A scope without cases in that window is not
 * blocked (an empty result shows nothing; older periods are checked per result). Administrators are not restricted.
 * The all-time hospital minimum of the choice lists and the URL check stays in place on top of this.
 */
final class ScopeChoiceEligibility implements ResetInterface
{
    /** @var array<string, mixed> */
    private array $memo = [];

    public function __construct(
        private readonly ScopeCasesPerHospitalReaderInterface $scopeCases,
        private readonly HospitalAccessInterface $hospitalAccess,
        private readonly HospitalCohortResolver $hospitalCohortResolver,
    ) {
    }

    #[\Override]
    public function reset(): void
    {
        $this->memo = [];
    }

    public function allowsState(?User $viewer, int $stateId): bool
    {
        return !\in_array($stateId, $this->blockedStateIds($viewer), true);
    }

    public function allowsDispatchArea(?User $viewer, int $dispatchAreaId): bool
    {
        return !\in_array($dispatchAreaId, $this->blockedDispatchAreaIds($viewer), true);
    }

    public function allowsCohort(?User $viewer, HospitalCohortKey $cohortKey): bool
    {
        if ($this->isUnrestricted($viewer)) {
            return true;
        }

        return $this->memo['cohort|'.$this->viewerKey($viewer).'|'.$cohortKey->value()] ??= $this->cohortPasses($viewer, $cohortKey);
    }

    /**
     * @return list<int> states whose cases of the last 12 months fail the rule for this viewer
     */
    public function blockedStateIds(?User $viewer): array
    {
        if ($this->isUnrestricted($viewer)) {
            return [];
        }

        /* @var list<int> */
        return $this->memo['state|'.$this->viewerKey($viewer)] ??= $this->failingScopeIds(
            $this->memo['state-cases'] ??= $this->scopeCases->byState(StatisticsPeriod::overviewPeriodStart()),
            $viewer,
        );
    }

    /**
     * @return list<int> dispatch areas whose cases of the last 12 months fail the rule for this viewer
     */
    public function blockedDispatchAreaIds(?User $viewer): array
    {
        if ($this->isUnrestricted($viewer)) {
            return [];
        }

        /* @var list<int> */
        return $this->memo['dispatch-area|'.$this->viewerKey($viewer)] ??= $this->failingScopeIds(
            $this->memo['dispatch-area-cases'] ??= $this->scopeCases->byDispatchArea(StatisticsPeriod::overviewPeriodStart()),
            $viewer,
        );
    }

    private function isUnrestricted(?User $viewer): bool
    {
        return $viewer instanceof User && $this->hospitalAccess->isAdminHospitalScopeUser($viewer);
    }

    /**
     * @param array<int, array<int, int>> $casesByScope
     *
     * @return list<int>
     */
    private function failingScopeIds(array $casesByScope, ?User $viewer): array
    {
        $own = $this->ownHospitalIds($viewer);
        $ids = [];
        foreach ($casesByScope as $scopeId => $casesByHospital) {
            if (!ComparisonPrivacyRule::isShown($casesByHospital, $own)) {
                $ids[] = $scopeId;
            }
        }

        return $ids;
    }

    private function cohortPasses(?User $viewer, HospitalCohortKey $cohortKey): bool
    {
        $cohort = $this->hospitalCohortResolver->resolve($cohortKey);
        $locations = $cohort->locationCodeValues();
        $tiers = $cohort->tierCodeValues();

        /** @var list<array{location: int, tier: int, hospital: int, cases: int}> $rows */
        $rows = $this->memo['cohort-cases'] ??= $this->scopeCases->byLocationAndTier(StatisticsPeriod::overviewPeriodStart());
        $casesByHospital = [];
        foreach ($rows as $row) {
            if (\in_array($row['location'], $locations, true) && \in_array($row['tier'], $tiers, true)) {
                $casesByHospital[$row['hospital']] = ($casesByHospital[$row['hospital']] ?? 0) + $row['cases'];
            }
        }

        return ComparisonPrivacyRule::isShown($casesByHospital, $this->ownHospitalIds($viewer));
    }

    /**
     * @return list<int>
     */
    private function ownHospitalIds(?User $viewer): array
    {
        return $viewer instanceof User ? $this->hospitalAccess->accessibleHospitalIds($viewer) : [];
    }

    private function viewerKey(?User $viewer): string
    {
        return (string) ($viewer?->getId() ?? 'anon');
    }
}
