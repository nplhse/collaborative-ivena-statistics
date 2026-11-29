<?php

declare(strict_types=1);

namespace App\Allocation\Application\Contracts;

use App\Allocation\Domain\Entity\Hospital;

/**
 * Saves hospitals whose location (coordinates and address) the caller changed, in one write.
 */
interface HospitalLocationWriterInterface
{
    /**
     * @param list<Hospital> $hospitals Hospitals loaded from the database; an empty list writes nothing
     */
    public function saveLocations(array $hospitals): void;
}
