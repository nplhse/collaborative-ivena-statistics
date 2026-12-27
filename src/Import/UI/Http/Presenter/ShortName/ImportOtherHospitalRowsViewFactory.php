<?php

declare(strict_types=1);

namespace App\Import\UI\Http\Presenter\ShortName;

use App\Allocation\Infrastructure\Repository\HospitalRepository;
use App\Import\Application\Service\ImportListAccess;
use App\Import\Application\Service\ImportUploadTargets;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Enum\ImportType;
use App\Import\Infrastructure\Repository\ImportRepository;
use App\User\Domain\Entity\User;

/**
 * The hospitals whose rows an allocation or closure file held, for the notice on the import page (#2647, #2669, ADR 055).
 */
final readonly class ImportOtherHospitalRowsViewFactory
{
    public function __construct(
        private HospitalRepository $hospitalRepository,
        private ImportRepository $importRepository,
        private ImportUploadTargets $uploadTargets,
        private ImportListAccess $importListAccess,
    ) {
    }

    /**
     * @return list<ImportOtherHospitalRowsView> most rows first
     */
    public function create(Import $import, User $viewer): array
    {
        $rows = $import->getShortNameReport()->otherHospitalRows ?? [];
        if ([] === $rows) {
            return [];
        }

        // jsonb does not keep the key order, so the order is set here.
        arsort($rows);
        $names = $this->hospitalRepository->findNamesByIds(array_keys($rows));
        $checksum = $import->getFileChecksum();
        $type = $import->getType() ?? ImportType::ALLOCATION;

        $views = [];
        foreach ($rows as $hospitalId => $count) {
            $views[] = new ImportOtherHospitalRowsView(
                hospitalId: $hospitalId,
                hospitalName: $names[$hospitalId] ?? '#'.$hospitalId,
                rows: $count,
                existingImportId: null !== $checksum && $this->importListAccess->canAccessImportHospital($viewer, $hospitalId)
                    ? $this->importRepository->findIdWithChecksum($type, $hospitalId, $checksum)
                    : null,
                canCreate: $this->uploadTargets->canImportFileFor($viewer, $import, $hospitalId),
            );
        }

        return $views;
    }
}
