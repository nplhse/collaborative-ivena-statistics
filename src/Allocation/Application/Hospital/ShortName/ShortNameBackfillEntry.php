<?php

declare(strict_types=1);

namespace App\Allocation\Application\Hospital\ShortName;

final readonly class ShortNameBackfillEntry
{
    /**
     * @param array<int, int> $rowsByHospital hospital id the files were imported for => rows with this name
     */
    public function __construct(
        public string $name,
        public ShortNameMatch $match,
        /** The name was stored before; an assignment to a hospital is kept as it is. */
        public bool $existing,
        /** Assigned by this run because it is the only name in the files of the hospital (#3404). */
        public bool $assignedAsOnlyName,
        /** The hospital the name belongs to after the run, null when unassigned. */
        public ?int $hospitalId,
        public array $rowsByHospital,
    ) {
    }

    /**
     * The name equals a catalog name but was not found in that hospital's files, for example a catalog entry named
     * like another hospital's IVENA short name. Reported whatever the margin to the second most similar hospital.
     */
    public function isCatalogConflict(): bool
    {
        return $this->match->isCatalogName()
            && null !== $this->match->bestHospitalId
            && !isset($this->rowsByHospital[$this->match->bestHospitalId]);
    }
}
