<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Doubles;

use App\Allocation\Application\Contracts\HospitalLocationWriterInterface;
use App\Allocation\Domain\Entity\Hospital;

/**
 * Keeps the saved location per hospital and the hospitals of every write.
 * HospitalLocationWriterContract proves that it behaves like DoctrineHospitalLocationWriter.
 */
final class InMemoryHospitalLocationWriter implements HospitalLocationWriterInterface
{
    /** @var list<list<string>> hospital names per write */
    public array $writes = [];

    /** @var array<int, array{?float, ?float, string}> latitude, longitude, city per hospital object */
    private array $stored = [];

    #[\Override]
    public function saveLocations(array $hospitals): void
    {
        if ([] === $hospitals) {
            return;
        }

        $this->writes[] = array_map(static fn (Hospital $hospital): string => (string) $hospital->getName(), $hospitals);
        foreach ($hospitals as $hospital) {
            $this->stored[spl_object_id($hospital)] = [$hospital->getLatitude(), $hospital->getLongitude(), $hospital->getAddress()->getCity()];
        }
    }

    /**
     * @return array{?float, ?float, string}|null
     */
    public function storedLocation(Hospital $hospital): ?array
    {
        return $this->stored[spl_object_id($hospital)] ?? null;
    }
}
