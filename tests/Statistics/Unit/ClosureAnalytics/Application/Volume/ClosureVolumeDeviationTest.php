<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\ClosureAnalytics\Application\Volume;

use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeDeviation;
use PHPUnit\Framework\TestCase;

final class ClosureVolumeDeviationTest extends TestCase
{
    public function testZeroExpectationKeepsAbsoluteDeviationAndDropsRelative(): void
    {
        self::assertEqualsWithDelta(4.0, ClosureVolumeDeviation::absolute(4.0, 0.0) ?? 0.0, 0.0001);
        self::assertNull(ClosureVolumeDeviation::relative(4.0, 0.0));
        self::assertNull(ClosureVolumeDeviation::relative(4.0, null));
        self::assertEqualsWithDelta(-2.0, ClosureVolumeDeviation::absolute(8.0, 10.0) ?? 0.0, 0.0001);
        self::assertEqualsWithDelta(-0.2, ClosureVolumeDeviation::relative(8.0, 10.0) ?? 0.0, 0.0001);
    }

    public function testHospitalShareUsesSummedNumeratorsAndDenominators(): void
    {
        $share = ClosureVolumeDeviation::share(10 + 10, 100 + 1000);
        $mean = ((10 / 100) + (10 / 1000)) / 2;

        self::assertEqualsWithDelta(20 / 1100, $share ?? 0.0, 0.0000001);
        self::assertNotEqualsWithDelta($mean, $share ?? 0.0, 0.0000001);
        self::assertNull(ClosureVolumeDeviation::share(5.0, 0.0));
    }
}
