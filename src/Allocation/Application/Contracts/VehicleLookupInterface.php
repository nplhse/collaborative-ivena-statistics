<?php

declare(strict_types=1);

namespace App\Allocation\Application\Contracts;

use App\Allocation\Domain\Entity\Vehicle;

/**
 * Loads the vehicle spellings the review changes (ADR 054, ADR 009).
 */
interface VehicleLookupInterface
{
    public function findById(int $id): ?Vehicle;

    /**
     * @param list<int> $ids
     *
     * @return list<Vehicle>
     */
    public function findByIds(array $ids): array;

    /**
     * @return list<Vehicle> the spellings that are aliases of $vehicle
     */
    public function findAliasesOf(Vehicle $vehicle): array;
}
