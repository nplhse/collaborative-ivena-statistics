<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\Doubles;

use App\Allocation\Application\Contracts\HospitalLocationWriterInterface;
use App\Allocation\Domain\Entity\Hospital;
use App\Tests\Allocation\Contract\HospitalLocationWriterContract;
use App\Tests\Allocation\Doubles\InMemoryHospitalLocationWriter;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

#[CoversNothing]
final class InMemoryHospitalLocationWriterTest extends TestCase
{
    use HospitalLocationWriterContract;

    private InMemoryHospitalLocationWriter $writer;

    protected function setUp(): void
    {
        $this->writer = new InMemoryHospitalLocationWriter();
    }

    public function testEveryWriteIsRecordedWithItsHospitals(): void
    {
        $this->writer->saveLocations([$this->hospital('North', 50.1, 8.6, 'Frankfurt'), $this->hospital('South', 49.9, 8.7, 'Darmstadt')]);

        self::assertSame([['North'], ['South'], ['North', 'South']], $this->writer->writes);
    }

    #[\Override]
    protected function writer(): HospitalLocationWriterInterface
    {
        return $this->writer;
    }

    #[\Override]
    protected function hospital(string $name, float $latitude, float $longitude, string $city): Hospital
    {
        $hospital = new Hospital()->setName($name)->setLatitude($latitude)->setLongitude($longitude);
        $hospital->getAddress()->setCity($city);
        $this->writer->saveLocations([$hospital]);

        return $hospital;
    }

    #[\Override]
    protected function storedLocation(Hospital $hospital): ?array
    {
        return $this->writer->storedLocation($hospital);
    }
}
