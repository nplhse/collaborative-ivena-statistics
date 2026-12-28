<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\Application\FreeText\Review;

use App\Allocation\Application\Contracts\VehicleLookupInterface;
use App\Allocation\Application\Contracts\VehicleReviewReaderInterface;
use App\Allocation\Application\FreeText\Extraction\CallSignExtractor;
use App\Allocation\Application\FreeText\Review\VehicleMergeTarget;
use App\Allocation\Domain\Entity\Vehicle;
use PHPUnit\Framework\TestCase;

final class VehicleMergeTargetTest extends TestCase
{
    public function testASuggestedSpellingIsFoundByItsId(): void
    {
        $vehicle = $this->createStub(Vehicle::class);
        $vehicles = $this->createMock(VehicleLookupInterface::class);
        $vehicles->expects(self::once())->method('findById')->with(42)->willReturn($vehicle);

        self::assertSame($vehicle, $this->target($vehicles, [])->resolve('42', 'ignored'));
    }

    public function testAnIdAboveTheRangeOfTheDatabaseIsNoTarget(): void
    {
        $vehicles = $this->createMock(VehicleLookupInterface::class);
        $vehicles->expects(self::never())->method('findById');

        self::assertNull($this->target($vehicles, [])->resolve('2147483648', 'ignored'));
    }

    public function testATypedSpellingIsReadLikeAnAllocationNote(): void
    {
        $vehicle = $this->createStub(Vehicle::class);
        $vehicles = $this->createMock(VehicleLookupInterface::class);
        $vehicles->expects(self::once())->method('findById')->with(7)->willReturn($vehicle);
        $query = $this->createMock(VehicleReviewReaderInterface::class);
        $query->expects(self::once())->method('findSpellings')->with('MTK', '3-83-1')->willReturn([7]);

        self::assertSame($vehicle, new VehicleMergeTarget($query, $vehicles, new CallSignExtractor())->resolve('', 'MTK 3/83/1'));
    }

    public function testATypedSpellingThatNamesSeveralSpellingsIsNoTarget(): void
    {
        self::assertNull($this->target($this->createStub(VehicleLookupInterface::class), [7, 8])->resolve('', 'MTK 3-83-1'));
    }

    public function testATypedSpellingThatNamesNothingIsNoTarget(): void
    {
        self::assertNull($this->target($this->createStub(VehicleLookupInterface::class), [])->resolve('', 'XY 9-99-9'));
    }

    public function testTextWithoutACallSignIsNoTarget(): void
    {
        $query = $this->createMock(VehicleReviewReaderInterface::class);
        $query->expects(self::never())->method('findSpellings');

        self::assertNull(new VehicleMergeTarget($query, $this->createStub(VehicleLookupInterface::class), new CallSignExtractor())->resolve('', 'no call sign'));
    }

    /**
     * @param list<int> $spellings ids that findSpellings() returns
     */
    private function target(VehicleLookupInterface $vehicles, array $spellings): VehicleMergeTarget
    {
        $query = $this->createStub(VehicleReviewReaderInterface::class);
        $query->method('findSpellings')->willReturn($spellings);

        return new VehicleMergeTarget($query, $vehicles, new CallSignExtractor());
    }
}
