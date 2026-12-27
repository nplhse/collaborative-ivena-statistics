<?php

declare(strict_types=1);

namespace App\Import\Application\ShortName;

use App\Allocation\Infrastructure\Repository\HospitalShortNameRepository;

/**
 * Loads the stored IVENA short names once per run and builds the row check for the import's hospital (#2647).
 */
final readonly class ShortNameRowCheckFactory
{
    public function __construct(private HospitalShortNameRepository $shortNameRepository)
    {
    }

    public function forHospital(int $hospitalId, ?string $assignedName = null): ShortNameRowCheck
    {
        return new ShortNameRowCheck($hospitalId, $this->shortNameRepository->findHospitalIdsByNormalizedName(), $assignedName);
    }
}
