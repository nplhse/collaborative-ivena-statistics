<?php

declare(strict_types=1);

namespace App\Statistics\CaseFlow\Application;

use App\Statistics\Application\Mapping\AllocationStatsHospitalLocationProjectionCode;
use App\Statistics\Application\Mapping\AllocationStatsHospitalTierProjectionCode;

final class CaseFlowDistributionBuilder
{
    /**
     * @return array<int, string>
     */
    public function tierLabelKeys(): array
    {
        return [
            AllocationStatsHospitalTierProjectionCode::Basic->value => 'stats.case_flow.tier.basic',
            AllocationStatsHospitalTierProjectionCode::Extended->value => 'stats.case_flow.tier.extended',
            AllocationStatsHospitalTierProjectionCode::Full->value => 'stats.case_flow.tier.full',
        ];
    }

    /**
     * @return array<int, string>
     */
    public function locationLabelKeys(): array
    {
        return [
            AllocationStatsHospitalLocationProjectionCode::Rural->value => 'stats.case_flow.location.rural',
            AllocationStatsHospitalLocationProjectionCode::Mixed->value => 'stats.case_flow.location.mixed',
            AllocationStatsHospitalLocationProjectionCode::Urban->value => 'stats.case_flow.location.urban',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function sizeLabelKeys(): array
    {
        return [
            'Small' => 'stats.case_flow.size.small',
            'Medium' => 'stats.case_flow.size.medium',
            'Large' => 'stats.case_flow.size.large',
        ];
    }
}
