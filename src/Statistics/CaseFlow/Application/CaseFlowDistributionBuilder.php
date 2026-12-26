<?php

declare(strict_types=1);

namespace App\Statistics\CaseFlow\Application;

use App\Statistics\Application\Mapping\AllocationStatsHospitalLocationProjectionCode;
use App\Statistics\Application\Mapping\AllocationStatsHospitalTierProjectionCode;

final class CaseFlowDistributionBuilder
{
    /**
     * @return array<string, string>
     */
    public function tierLabelKeys(): array
    {
        /** @var array<string, string> $labelKeys */
        $labelKeys = [
            (string) AllocationStatsHospitalTierProjectionCode::Basic->value => 'stats.case_flow.tier.basic',
            (string) AllocationStatsHospitalTierProjectionCode::Extended->value => 'stats.case_flow.tier.extended',
            (string) AllocationStatsHospitalTierProjectionCode::Full->value => 'stats.case_flow.tier.full',
        ];

        return $labelKeys;
    }

    /**
     * @return array<string, string>
     */
    public function locationLabelKeys(): array
    {
        /** @var array<string, string> $labelKeys */
        $labelKeys = [
            (string) AllocationStatsHospitalLocationProjectionCode::Rural->value => 'stats.case_flow.location.rural',
            (string) AllocationStatsHospitalLocationProjectionCode::Mixed->value => 'stats.case_flow.location.mixed',
            (string) AllocationStatsHospitalLocationProjectionCode::Urban->value => 'stats.case_flow.location.urban',
        ];

        return $labelKeys;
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
