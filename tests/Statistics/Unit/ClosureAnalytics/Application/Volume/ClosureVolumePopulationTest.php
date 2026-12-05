<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\ClosureAnalytics\Application\Volume;

use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumePopulation;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeStratum;
use PHPUnit\Framework\TestCase;

final class ClosureVolumePopulationTest extends TestCase
{
    public function testCareLevelLimitsThePopulationAndSpecialityIsNotAKey(): void
    {
        self::assertSame([1], ClosureVolumePopulation::urgenciesForCareLevel('emergency'));
        self::assertSame([1, 2, 3], ClosureVolumePopulation::urgenciesForCareLevel('other'));
        self::assertFalse(ClosureVolumePopulation::covers('emergency', ClosureVolumeStratum::Sk2));
        self::assertTrue(ClosureVolumePopulation::covers('other', ClosureVolumeStratum::Sk2));
    }
}
