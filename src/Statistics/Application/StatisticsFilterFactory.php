<?php

declare(strict_types=1);

namespace App\Statistics\Application;

use App\Allocation\Domain\Enum\HospitalPermission;
use App\Statistics\Application\Cohort\HospitalCohortEligibilityChecker;
use App\Statistics\Application\Cohort\HospitalCohortKey;
use App\Statistics\Application\Cohort\HospitalCohortResolver;
use App\Statistics\Application\Contract\HospitalAccessInterface;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\DTO\StatisticsFilterInput;
use App\Statistics\Application\DTO\StatisticsFilterNotice;
use App\Statistics\Application\DTO\StatisticsFilterPeriod;
use App\Statistics\Application\DTO\StatisticsFilterScope;
use App\Statistics\Infrastructure\Query\Overview\CountDistinctHospitalsForDispatchAreaQuery;
use App\Statistics\Infrastructure\Query\Overview\CountDistinctHospitalsForStateQuery;
use App\User\Domain\Entity\User;
use Psr\Clock\ClockInterface;

final readonly class StatisticsFilterFactory
{
    public function __construct(
        private HospitalAccessInterface $hospitalAccess,
        private HospitalCohortResolver $hospitalCohortResolver,
        private HospitalCohortEligibilityChecker $hospitalCohortEligibilityChecker,
        private CountDistinctHospitalsForStateQuery $countDistinctHospitalsForStateQuery,
        private CountDistinctHospitalsForDispatchAreaQuery $countDistinctHospitalsForDispatchAreaQuery,
        private ClockInterface $clock,
        private ScopeChoiceEligibility $scopeChoiceEligibility,
    ) {
    }

    public function createFromInput(
        StatisticsFilterInput $input,
        ?User $user,
        HospitalPermission $hospitalPermission = HospitalPermission::Statistics,
    ): StatisticsFilter {
        $normalized = $this->normalizeScopeInput(
            $input->scope,
            $input->hospital,
            $input->cohort,
            $input->state,
            $input->dispatchArea,
        );
        $explicitMyHospitalsInUrl = $input->hasScopeQueryParameter
            && StatisticsFilterScope::MyHospitals === StatisticsFilterScope::tryFrom($normalized['scope']);
        $scope = $this->parseScope($normalized['scope']);
        $period = $this->parsePeriod($input->period);
        $cohortType = $this->parseCohortType($normalized['cohort']);
        $notice = null;
        $requiresPublicRedirect = false;

        if (!$user instanceof User && StatisticsFilterScope::MyHospitals === $scope) {
            $scope = StatisticsFilterScope::Public;
        }

        $hospitalId = StatisticsQueryValue::parsePositiveInt($normalized['hospital']);
        $stateId = StatisticsQueryValue::parsePositiveInt($normalized['state']);
        $dispatchAreaId = StatisticsQueryValue::parsePositiveInt($normalized['dispatch_area']);
        if (StatisticsFilterScope::Hospital === $scope && (null === $hospitalId || $hospitalId <= 0)) {
            $scope = StatisticsFilterScope::MyHospitals;
            $hospitalId = null;
        }

        if (StatisticsFilterScope::Hospital === $scope && $user instanceof User && null !== $hospitalId && !$this->hospitalAccess->canSelectHospitalScope($user, $hospitalId, $hospitalPermission)) {
            if ($this->hospitalAccess->canUseMyHospitalsScope($user, $hospitalPermission)) {
                $scope = StatisticsFilterScope::MyHospitals;
            } else {
                $scope = StatisticsFilterScope::Public;
                $requiresPublicRedirect = true;
            }
            $hospitalId = null;
        }

        if (StatisticsFilterScope::Hospital !== $scope) {
            $hospitalId = null;
        }
        if (StatisticsFilterScope::State !== $scope) {
            $stateId = null;
        }
        if (StatisticsFilterScope::DispatchArea !== $scope) {
            $dispatchAreaId = null;
        }

        if (StatisticsFilterScope::HospitalCohort !== $scope) {
            $cohortType = null;
        } elseif (!$cohortType instanceof HospitalCohortKey) {
            $scope = $user instanceof User && $this->hospitalAccess->canUseMyHospitalsScope($user, $hospitalPermission)
                ? StatisticsFilterScope::MyHospitals
                : StatisticsFilterScope::Public;
        } else {
            $cohort = $this->hospitalCohortResolver->resolve($cohortType);
            if (!$this->hospitalCohortEligibilityChecker->hasMinimumParticipants($cohort)
                || !$this->scopeChoiceEligibility->allowsCohort($user, $cohortType)) {
                $scope = StatisticsFilterScope::Public;
                $cohortType = null;
                $notice = StatisticsFilterNotice::CohortTooSmall;
                $requiresPublicRedirect = true;
            }
        }

        if (StatisticsFilterScope::State === $scope && (
            null === $stateId
            || ($this->countDistinctHospitalsForStateQuery)($stateId) < ScopePrivacyPolicy::MIN_HOSPITALS
            || !$this->scopeChoiceEligibility->allowsState($user, $stateId)
        )) {
            $scope = StatisticsFilterScope::Public;
            $stateId = null;
            $notice = StatisticsFilterNotice::StateInvalid;
            $requiresPublicRedirect = true;
        }

        if (StatisticsFilterScope::DispatchArea === $scope && (
            null === $dispatchAreaId
            || ($this->countDistinctHospitalsForDispatchAreaQuery)($dispatchAreaId) < ScopePrivacyPolicy::MIN_HOSPITALS
            || !$this->scopeChoiceEligibility->allowsDispatchArea($user, $dispatchAreaId)
        )) {
            $scope = StatisticsFilterScope::Public;
            $dispatchAreaId = null;
            $notice = StatisticsFilterNotice::DispatchAreaInvalid;
            $requiresPublicRedirect = true;
        }

        $referenceYear = $this->parseYear($input->year);
        $referenceMonth = StatisticsQueryValue::parsePositiveInt($input->month);
        $referenceQuarter = $this->parseQuarter($input->quarter);

        if (StatisticsFilterPeriod::Year === $period) {
            $referenceYear ??= (int) $this->clock->now()->format('Y');
            $referenceMonth = null;
            $referenceQuarter = null;
        } elseif (StatisticsFilterPeriod::Quarter === $period) {
            $now = $this->clock->now();
            $referenceYear ??= (int) $now->format('Y');
            $referenceQuarter ??= (int) ceil((int) $now->format('n') / 3);
            $referenceQuarter = max(1, min(4, $referenceQuarter));
            $referenceMonth = null;
        } elseif (StatisticsFilterPeriod::Month === $period) {
            $now = $this->clock->now();
            $referenceYear ??= (int) $now->format('Y');
            $referenceMonth ??= (int) $now->format('n');
            $referenceMonth = max(1, min(12, $referenceMonth));
            $referenceQuarter = null;
        } else {
            $referenceYear = null;
            $referenceMonth = null;
            $referenceQuarter = null;
        }

        if (StatisticsFilterScope::MyHospitals === $scope && (!$user instanceof User || !$this->hospitalAccess->canUseMyHospitalsScope($user, $hospitalPermission))) {
            $scope = StatisticsFilterScope::Public;
            if ($explicitMyHospitalsInUrl) {
                $requiresPublicRedirect = true;
            }
        }

        if (StatisticsFilterScope::Hospital === $scope && $user instanceof User && null !== $hospitalId && !$this->hospitalAccess->canSelectHospitalScope($user, $hospitalId, $hospitalPermission)) {
            $scope = StatisticsFilterScope::Public;
            $hospitalId = null;
            $requiresPublicRedirect = true;
        }

        if (!$user instanceof User && StatisticsFilterScope::Hospital === $scope) {
            $scope = StatisticsFilterScope::Public;
            $hospitalId = null;
        }

        return new StatisticsFilter(
            $scope,
            $hospitalId,
            $cohortType,
            $period,
            $referenceYear,
            $referenceMonth,
            $referenceQuarter,
            $notice,
            $requiresPublicRedirect,
            $stateId,
            $dispatchAreaId,
            $hospitalPermission,
        );
    }

    /**
     * @return array{scope: string, hospital: string, cohort: string, state: string, dispatch_area: string}
     */
    private function normalizeScopeInput(string $scopeRaw, string $hospitalRaw, string $cohortRaw, string $stateRaw, string $dispatchAreaRaw): array
    {
        if (!str_contains($scopeRaw, ':')) {
            return [
                'scope' => $scopeRaw,
                'hospital' => $hospitalRaw,
                'cohort' => $cohortRaw,
                'state' => $stateRaw,
                'dispatch_area' => $dispatchAreaRaw,
            ];
        }

        [$scopeToken, $operand] = array_pad(explode(':', $scopeRaw, 2), 2, '');
        $scopeToken = trim($scopeToken);
        $operand = trim($operand);
        if ('' === $scopeToken || '' === $operand) {
            return [
                'scope' => $scopeRaw,
                'hospital' => $hospitalRaw,
                'cohort' => $cohortRaw,
                'state' => $stateRaw,
                'dispatch_area' => $dispatchAreaRaw,
            ];
        }

        $scope = StatisticsFilterScope::tryFrom($scopeToken);
        if (!$scope instanceof StatisticsFilterScope) {
            return [
                'scope' => $scopeRaw,
                'hospital' => $hospitalRaw,
                'cohort' => $cohortRaw,
                'state' => $stateRaw,
                'dispatch_area' => $dispatchAreaRaw,
            ];
        }

        if (StatisticsFilterScope::Hospital === $scope && '' === $hospitalRaw) {
            $hospitalRaw = $operand;
        }

        if (StatisticsFilterScope::HospitalCohort === $scope && '' === $cohortRaw) {
            $cohortRaw = $operand;
        }
        if (StatisticsFilterScope::State === $scope && '' === $stateRaw) {
            $stateRaw = $operand;
        }
        if (StatisticsFilterScope::DispatchArea === $scope && '' === $dispatchAreaRaw) {
            $dispatchAreaRaw = $operand;
        }

        return [
            'scope' => $scope->value,
            'hospital' => $hospitalRaw,
            'cohort' => $cohortRaw,
            'state' => $stateRaw,
            'dispatch_area' => $dispatchAreaRaw,
        ];
    }

    private function parseScope(string $raw): StatisticsFilterScope
    {
        return StatisticsFilterScope::tryFrom($raw) ?? StatisticsFilterScope::Public;
    }

    private function parsePeriod(string $raw): StatisticsFilterPeriod
    {
        return StatisticsFilterPeriod::tryFrom($raw) ?? StatisticsFilterPeriod::Last12Months;
    }

    private function parseCohortType(string $raw): ?HospitalCohortKey
    {
        if ('' === $raw) {
            return null;
        }

        return HospitalCohortKey::tryFrom($raw);
    }

    /**
     * A period ends on the first day of the next year, and dates are written with four digits.
     */
    private function parseYear(mixed $value): ?int
    {
        $year = StatisticsQueryValue::parsePositiveInt($value);

        return null !== $year && $year < 9999 ? $year : null;
    }

    private function parseQuarter(mixed $value): ?int
    {
        $parsed = StatisticsQueryValue::parsePositiveInt($value);
        if (null === $parsed) {
            return null;
        }

        return max(1, min(4, $parsed));
    }
}
