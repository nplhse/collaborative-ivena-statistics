<?php

declare(strict_types=1);

namespace App\Import\UI\Http\Presenter\ShortName;

use App\Allocation\Domain\Entity\HospitalShortName;
use App\Allocation\Infrastructure\Repository\HospitalShortNameRepository;
use App\Import\Domain\Entity\Import;

/**
 * The short names the last run did not know, for the table on the import page. The report of the run stays as it is
 * until the import is processed again, so the current assignment is looked up here (#3404).
 */
final readonly class ImportUnknownShortNameViewFactory
{
    public function __construct(
        private HospitalShortNameRepository $shortNames,
    ) {
    }

    /**
     * @return list<ImportUnknownShortNameView> most rows first
     */
    public function create(Import $import): array
    {
        $rows = $import->getShortNameReport()->unknownNameRows ?? [];
        if ([] === $rows) {
            return [];
        }

        arsort($rows);
        $hospitalIds = $this->shortNames->findHospitalIdsByNormalizedName();

        $views = [];
        foreach ($rows as $name => $count) {
            $name = (string) $name;
            $hospitalId = $hospitalIds[HospitalShortName::normalize($name)] ?? null;
            $views[] = new ImportUnknownShortNameView(
                name: $name,
                rows: $count,
                assigned: null !== $hospitalId,
                assignedToImportHospital: null !== $hospitalId && $hospitalId === $import->getHospital()?->getId(),
            );
        }

        return $views;
    }
}
