<?php

declare(strict_types=1);

namespace App\Import\Application\ShortName;

use App\Import\Domain\Enum\ImportType;

/** The short names in the stored file of one import. */
final readonly class StoredFileShortNames
{
    /**
     * @param list<int>              $reportedHospitalIds other hospitals whose rows the last run already skipped
     * @param array<int|string, int> $rowsByName          normalized short name => rows
     */
    public function __construct(
        public int $importId,
        public int $hospitalId,
        public ImportType $type,
        private array $reportedHospitalIds,
        private array $rowsByName,
    ) {
    }

    /**
     * Rows of other hospitals that the import still holds, because it did not run since their names are assigned.
     *
     * @param array<int|string, int> $hospitalByName normalized short name => hospital id
     *
     * @return array<int, int> hospital id => rows
     */
    public function rowsStoredForOtherHospitals(array $hospitalByName): array
    {
        $rows = [];
        foreach ($this->rowsByName as $name => $count) {
            $owner = $hospitalByName[$name] ?? null;
            if (null === $owner || $owner === $this->hospitalId || \in_array($owner, $this->reportedHospitalIds, true)) {
                continue;
            }
            $rows[$owner] = ($rows[$owner] ?? 0) + $count;
        }

        return $rows;
    }
}
