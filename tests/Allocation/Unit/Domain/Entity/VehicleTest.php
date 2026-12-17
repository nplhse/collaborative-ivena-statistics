<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\Domain\Entity;

use App\Allocation\Domain\Entity\DispatchArea;
use App\Allocation\Domain\Entity\Vehicle;
use App\Allocation\Domain\Enum\VehicleDispatchAreaBasis;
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

    public function testASpellingWithoutCodeTakesTheDispatchAreaOfItsAllocationAsAssumed(): void
    {
        $area = new DispatchArea();
        $vehicle = new Vehicle('3-83-1', VehicleType::RTW, VehicleTypeBasis::MIDDLE_GROUP, new \DateTimeImmutable('2026-12-15'), null, $area);

        self::assertSame($area, $vehicle->getDispatchArea());
        self::assertSame(VehicleDispatchAreaBasis::ASSUMED, $vehicle->getDispatchAreaBasis());
    }

    public function testConfirmingWithAnotherTypeMarksTheTypeAsChosenByHand(): void
    {
        $area = new DispatchArea();
        $now = new \DateTimeImmutable('2026-12-16 09:00:00');
        $vehicle = new Vehicle('3-83-1', VehicleType::RTW, VehicleTypeBasis::MIDDLE_GROUP, new \DateTimeImmutable('2026-12-15'), 'MTK');

        $vehicle->confirm(VehicleType::NEF, $area, $now);

        self::assertSame(VehicleStatus::CONFIRMED, $vehicle->getStatus());
        self::assertSame(VehicleType::NEF, $vehicle->getType());
        self::assertSame(VehicleTypeBasis::MANUAL, $vehicle->getTypeBasis());
        self::assertSame($area, $vehicle->getDispatchArea());
        self::assertSame(VehicleDispatchAreaBasis::ASSIGNED, $vehicle->getDispatchAreaBasis());
        self::assertSame($now, $vehicle->getUpdatedAt());
    }

    public function testConfirmingWithTheProposedTypeKeepsItsBasis(): void
    {
        $vehicle = new Vehicle('3-83-1', VehicleType::RTW, VehicleTypeBasis::MIDDLE_GROUP, new \DateTimeImmutable('2026-12-15'), 'MTK');

        $vehicle->confirm(VehicleType::RTW, new DispatchArea(), new \DateTimeImmutable('2026-12-16'));

        self::assertSame(VehicleTypeBasis::MIDDLE_GROUP, $vehicle->getTypeBasis());
    }

    public function testASpellingWithoutCodeKeepsItsDispatchAreaWhenConfirmed(): void
    {
        $assumed = new DispatchArea();
        $vehicle = new Vehicle('3-83-1', VehicleType::RTW, VehicleTypeBasis::MIDDLE_GROUP, new \DateTimeImmutable('2026-12-15'), null, $assumed);

        $vehicle->confirm(VehicleType::RTW, new DispatchArea(), new \DateTimeImmutable('2026-12-16'));

        self::assertSame($assumed, $vehicle->getDispatchArea());
        self::assertSame(VehicleDispatchAreaBasis::ASSIGNED, $vehicle->getDispatchAreaBasis());
    }

    public function testASpellingWithCodeCanBeConfirmedWithUnknownDispatchArea(): void
    {
        $vehicle = new Vehicle('3-83-1', VehicleType::RTW, VehicleTypeBasis::MIDDLE_GROUP, new \DateTimeImmutable('2026-12-15'), 'MTK');
        $vehicle->assignDispatchArea(new DispatchArea(), new \DateTimeImmutable('2026-12-15'));

        $vehicle->confirm(VehicleType::RTW, null, new \DateTimeImmutable('2026-12-16'));

        self::assertSame(VehicleStatus::CONFIRMED, $vehicle->getStatus());
        self::assertNull($vehicle->getDispatchArea());
        self::assertNull($vehicle->getDispatchAreaBasis());
    }

    public function testASpellingWithoutCodeNeedsTheDispatchAreaOfItsAllocations(): void
    {
        $vehicle = new Vehicle('3-83-1', VehicleType::RTW, VehicleTypeBasis::MIDDLE_GROUP, new \DateTimeImmutable('2026-12-15'));

        $this->expectException(\DomainException::class);
        $vehicle->confirm(VehicleType::RTW, null, new \DateTimeImmutable('2026-12-16'));
    }

    public function testRejectingMarksTheSpellingAsRejected(): void
    {
        $now = new \DateTimeImmutable('2026-12-16');
        $vehicle = new Vehicle('3-83-1', VehicleType::RTW, VehicleTypeBasis::MIDDLE_GROUP, new \DateTimeImmutable('2026-12-15'));

        $vehicle->reject($now);

        self::assertSame(VehicleStatus::REJECTED, $vehicle->getStatus());
        self::assertSame($now, $vehicle->getUpdatedAt());
    }

    public function testAnOpenSpellingWithCodeTakesADispatchAreaAndStaysOpen(): void
    {
        $area = new DispatchArea();
        $vehicle = new Vehicle('3-83-1', VehicleType::RTW, VehicleTypeBasis::MIDDLE_GROUP, new \DateTimeImmutable('2026-12-15'), 'MTK');

        $vehicle->assignDispatchArea($area, new \DateTimeImmutable('2026-12-16'));

        self::assertSame($area, $vehicle->getDispatchArea());
        self::assertSame(VehicleDispatchAreaBasis::ASSIGNED, $vehicle->getDispatchAreaBasis());
        self::assertSame(VehicleStatus::PROPOSED, $vehicle->getStatus());
    }

    public function testASpellingWithoutCodeTakesNoDispatchAreaFromTheBulkAction(): void
    {
        $vehicle = new Vehicle('3-83-1', VehicleType::RTW, VehicleTypeBasis::MIDDLE_GROUP, new \DateTimeImmutable('2026-12-15'));

        $this->expectException(\DomainException::class);
        $vehicle->assignDispatchArea(new DispatchArea(), new \DateTimeImmutable('2026-12-16'));
    }

    public function testAnAdministratorCanReopenADecidedSpelling(): void
    {
        $vehicle = $this->vehicle('MTK');
        $vehicle->reject(new \DateTimeImmutable('2026-12-16'));

        $vehicle->reopen(new \DateTimeImmutable('2026-12-17'));

        self::assertSame(VehicleStatus::PROPOSED, $vehicle->getStatus());
    }

    public function testASpellingBecomesAnAliasAndIsOpenAgainWhenUnlinked(): void
    {
        $canonical = $this->vehicle('MTK');
        $alias = $this->vehicle(null);
        $alias->reject(new \DateTimeImmutable('2026-12-16'));

        $alias->linkAsAliasOf($canonical, new \DateTimeImmutable('2026-12-16'));
        self::assertSame($canonical, $alias->getAliasOf());

        $alias->unlinkAlias(new \DateTimeImmutable('2026-12-17'));
        self::assertNull($alias->getAliasOf());
        self::assertSame(VehicleStatus::PROPOSED, $alias->getStatus());
    }

    public function testAliasesAreOneLevelDeep(): void
    {
        $canonical = $this->vehicle('MTK');
        $alias = $this->vehicle(null);
        $alias->linkAsAliasOf($canonical, new \DateTimeImmutable('2026-12-16'));

        $this->expectException(\DomainException::class);
        $this->vehicle('RTK')->linkAsAliasOf($alias, new \DateTimeImmutable('2026-12-16'));
    }

    public function testASpellingIsNoAliasOfItself(): void
    {
        $vehicle = $this->vehicle('MTK');

        $this->expectException(\DomainException::class);
        $vehicle->linkAsAliasOf($vehicle, new \DateTimeImmutable('2026-12-16'));
    }

    public function testAnAliasIsReopenedOnlyByUnlinkingIt(): void
    {
        $alias = $this->vehicle(null);
        $alias->linkAsAliasOf($this->vehicle('MTK'), new \DateTimeImmutable('2026-12-16'));

        $this->expectException(\DomainException::class);
        $alias->reopen(new \DateTimeImmutable('2026-12-17'));
    }

    public function testOnlyAnAliasCanBeUnlinked(): void
    {
        $this->expectException(\DomainException::class);
        $this->vehicle('MTK')->unlinkAlias(new \DateTimeImmutable('2026-12-17'));
    }

    private function vehicle(?string $regionCode): Vehicle
    {
        return new Vehicle('3-83-1', VehicleType::RTW, VehicleTypeBasis::MIDDLE_GROUP, new \DateTimeImmutable('2026-12-15'), $regionCode, null === $regionCode ? new DispatchArea() : null);
    }
}
