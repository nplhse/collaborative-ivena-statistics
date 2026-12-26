<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\CaseFlow\Application;

use App\Statistics\Application\Mapping\AllocationStatsHospitalTierProjectionCode;
use App\Statistics\CaseFlow\Application\CaseFlowDistributionBuilder;
use PHPUnit\Framework\TestCase;

final class CaseFlowDistributionBuilderTest extends TestCase
{
    private CaseFlowDistributionBuilder $builder;

    #[\Override]
    protected function setUp(): void
    {
        $this->builder = new CaseFlowDistributionBuilder();
    }

    public function testTierLabelKeysUseStringProjectionCodes(): void
    {
        $keys = $this->builder->tierLabelKeys();

        self::assertArrayHasKey(
            (string) AllocationStatsHospitalTierProjectionCode::Full->value,
            $keys,
        );
        self::assertArrayHasKey(
            (string) AllocationStatsHospitalTierProjectionCode::Basic->value,
            $keys,
        );
    }
}
