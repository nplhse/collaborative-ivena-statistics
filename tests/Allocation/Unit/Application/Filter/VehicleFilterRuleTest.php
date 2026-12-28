<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\Application\Filter;

use App\Allocation\Application\Filter\VehicleFilterRule;
use App\Allocation\Domain\Enum\VehicleType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class VehicleFilterRuleTest extends TestCase
{
    /**
     * @return iterable<string, array{?string, VehicleType|string|null}>
     */
    public static function values(): iterable
    {
        yield 'missing' => [null, null];
        yield 'empty' => ['', null];
        yield 'any' => ['any', VehicleFilterRule::ANY];
        yield 'type' => ['nef', VehicleType::NEF];
        yield 'unknown type is not offered' => ['unknown', null];
        yield 'invalid' => ['bogus', null];
    }

    #[DataProvider('values')]
    public function testFromQuery(?string $value, VehicleType|string|null $expected): void
    {
        self::assertSame($expected, VehicleFilterRule::fromQuery($value));
    }

    public function testTheOfferedTypesLeaveOutUnknown(): void
    {
        self::assertSame(
            [VehicleType::RTW, VehicleType::NEF, VehicleType::KTW, VehicleType::ITW, VehicleType::NAW, VehicleType::RTH],
            VehicleFilterRule::types(),
        );
    }
}
