<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\Domain\Enum;

use App\Allocation\Domain\Enum\AllocationUrgency;
use App\Allocation\Domain\Enum\ClosureCareLevel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ClosureCareLevelTest extends TestCase
{
    /**
     * @return iterable<string, array{ClosureCareLevel, list<AllocationUrgency>}>
     */
    public static function careLevels(): iterable
    {
        yield 'SK1 closes only SK1' => [ClosureCareLevel::EMERGENCY, [AllocationUrgency::EMERGENCY]];
        yield 'SK2 closes only SK2' => [ClosureCareLevel::INPATIENT, [AllocationUrgency::INPATIENT]];
        yield 'SK3 closes only SK3' => [ClosureCareLevel::OUTPATIENT, [AllocationUrgency::OUTPATIENT]];
        yield 'other closes SK1 to SK3' => [ClosureCareLevel::OTHER, AllocationUrgency::cases()];
    }

    /**
     * @param list<AllocationUrgency> $expected
     */
    #[DataProvider('careLevels')]
    public function testCareLevelClosesItsUrgencies(ClosureCareLevel $level, array $expected): void
    {
        self::assertSame($expected, $level->closesUrgencies());
    }
}
