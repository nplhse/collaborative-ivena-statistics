<?php

declare(strict_types=1);

namespace App\Statistics\Application\Cohort;

use App\Statistics\Application\ScopePrivacyPolicy;
use App\Statistics\Infrastructure\Query\Overview\CountDistinctHospitalsByCohortQuery;
use Symfony\Contracts\Service\ResetInterface;

final class HospitalCohortEligibilityChecker implements ResetInterface
{
    /** @var array<string, bool> */
    private array $memo = [];

    public function __construct(
        private readonly CountDistinctHospitalsByCohortQuery $countDistinctHospitalsByCohortQuery,
    ) {
    }

    #[\Override]
    public function reset(): void
    {
        $this->memo = [];
    }

    public function hasMinimumParticipants(HospitalCohort $cohort, int $minimumParticipants = ScopePrivacyPolicy::MIN_HOSPITALS): bool
    {
        $cacheKey = $cohort->key->value().'|'.$minimumParticipants;
        if (\array_key_exists($cacheKey, $this->memo)) {
            return $this->memo[$cacheKey];
        }

        $eligible = ($this->countDistinctHospitalsByCohortQuery)($cohort) >= $minimumParticipants;
        $this->memo[$cacheKey] = $eligible;

        return $eligible;
    }
}
