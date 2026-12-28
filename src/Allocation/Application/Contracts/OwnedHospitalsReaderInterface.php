<?php

declare(strict_types=1);

namespace App\Allocation\Application\Contracts;

interface OwnedHospitalsReaderInterface
{
    /**
     * Hospitals the user is the owner of.
     *
     * @return list<int>
     */
    public function ownedHospitalIds(int $userId): array;
}
