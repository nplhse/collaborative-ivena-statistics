<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\Domain\Entity;

use App\Allocation\Domain\Entity\DispatchArea;
use App\Allocation\Domain\Entity\Hospital;
use PHPUnit\Framework\TestCase;

final class DispatchAreaTest extends TestCase
{
    public function testConstructorInitializesDefaults(): void
    {
        $area = new DispatchArea();

        $this->assertCount(0, $area->getHospitals());
    }

    public function testToStringFallsBackWithoutName(): void
    {
        $area = new DispatchArea();

        $label = (string) $area;

        $this->assertSame('No name', $label);
    }

    public function testToStringShowsTheName(): void
    {
        $area = new DispatchArea()->setName('Test Area');

        $label = (string) $area;

        $this->assertSame('Test Area', $label);
    }

    public function testAddHospitalSetsBothSides(): void
    {
        $area = new DispatchArea();
        $hospital = new Hospital();

        $area->addHospital($hospital);

        $this->assertSame($area, $hospital->getDispatchArea());
        $this->assertTrue($area->getHospitals()->contains($hospital));
    }

    public function testAddingTheSameHospitalTwiceKeepsOneEntry(): void
    {
        $area = new DispatchArea();
        $hospital = new Hospital();
        $area->addHospital($hospital);

        $area->addHospital($hospital);

        $this->assertCount(1, $area->getHospitals());
    }

    public function testRemoveHospitalUnsetsOwningSide(): void
    {
        $area = new DispatchArea();
        $hospital = new Hospital();

        $area->addHospital($hospital);
        $area->removeHospital($hospital);

        $this->assertFalse($area->getHospitals()->contains($hospital));
        $this->assertNull($hospital->getDispatchArea());
    }
}
