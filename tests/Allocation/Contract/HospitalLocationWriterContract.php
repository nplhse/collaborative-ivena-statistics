<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Contract;

use App\Allocation\Application\Contracts\HospitalLocationWriterInterface;
use App\Allocation\Domain\Entity\Hospital;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Expectations every HospitalLocationWriterInterface meets.
 */
abstract class HospitalLocationWriterContract extends KernelTestCase
{
    public function testTheChangedLocationsOfAllHospitalsAreStored(): void
    {
        $north = $this->hospital('North', 50.1, 8.6, 'Frankfurt');
        $south = $this->hospital('South', 49.9, 8.7, 'Darmstadt');
        $north->setLatitude(51.3)->setLongitude(9.5)->getAddress()->setCity('Kassel');
        $south->setLatitude(49.4)->setLongitude(8.7);

        $this->writer()->saveLocations([$north, $south]);

        self::assertSame([51.3, 9.5, 'Kassel'], $this->storedLocation($north));
        self::assertSame([49.4, 8.7, 'Darmstadt'], $this->storedLocation($south));
    }

    public function testAnEmptyListStoresNothing(): void
    {
        $hospital = $this->hospital('North', 50.1, 8.6, 'Frankfurt');
        $hospital->setLatitude(51.3)->setLongitude(9.5);

        $this->writer()->saveLocations([]);

        self::assertSame([50.1, 8.6, 'Frankfurt'], $this->storedLocation($hospital));
    }

    abstract protected function writer(): HospitalLocationWriterInterface;

    /** A hospital whose location is already stored with these values. */
    abstract protected function hospital(string $name, float $latitude, float $longitude, string $city): Hospital;

    /**
     * @return array{?float, ?float, string}|null latitude, longitude, city as stored
     */
    abstract protected function storedLocation(Hospital $hospital): ?array;
}
