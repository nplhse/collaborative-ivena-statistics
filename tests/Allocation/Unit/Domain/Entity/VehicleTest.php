<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\Domain\Entity;

use App\Allocation\Domain\Entity\Vehicle;
use App\Allocation\Domain\Enum\VehicleStatus;
use App\Allocation\Domain\Enum\VehicleType;
use App\Allocation\Domain\Enum\VehicleTypeBasis;
use PHPUnit\Framework\TestCase;

final class VehicleTest extends TestCase
{
    public function testANewSpellingStartsAsProposedWithoutCodeOrDispatchArea(): void
    {
        $createdAt = new \DateTimeImmutable('2026-12-15 10:00:00');
        $vehicle = new Vehicle('3-83-1', VehicleType::RTW, VehicleTypeBasis::MIDDLE_GROUP, $createdAt);

        self::assertSame('3-83-1', $vehicle->getCallSign());
        self::assertSame(VehicleType::RTW, $vehicle->getType());
        self::assertSame(VehicleTypeBasis::MIDDLE_GROUP, $vehicle->getTypeBasis());
        self::assertSame(VehicleStatus::PROPOSED, $vehicle->getStatus());
        self::assertSame($createdAt, $vehicle->getCreatedAt());
        self::assertNull($vehicle->getRegionCode());
        self::assertNull($vehicle->getDispatchArea());
        self::assertNull($vehicle->getId());
    }
}
