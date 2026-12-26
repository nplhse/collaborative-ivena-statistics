<?php

declare(strict_types=1);

namespace App\Import\Application\Service;

use App\Import\Domain\Entity\Import;
use App\Import\Infrastructure\Repository\ImportBatchRunItemRepository;
use Doctrine\ORM\EntityManagerInterface;

final readonly class ImportDeletionService
{
    public function __construct(
        private EntityManagerInterface $em,
        private ImportRelatedDataCleanupService $relatedDataCleanup,
        private ImportBatchRunItemRepository $importBatchRunItemRepository,
        private ImportFileSharing $fileSharing,
    ) {
    }

    /**
     * Deletes the import with its result rows, files and batch items. A source file that other imports use is kept.
     *
     * @param bool $refreshMaterializedView false defers a needed view refresh to the caller (bulk deletion)
     *
     * @return bool true when a view refresh is needed but was deferred
     */
    public function delete(Import $import, bool $refreshMaterializedView = true): bool
    {
        $importId = (int) $import->getId();

        $deferredRefresh = $this->relatedDataCleanup->removeAll($import, refreshMaterializedView: $refreshMaterializedView);
        $this->relatedDataCleanup->deleteRejectFile($import);

        $this->fileSharing->whileLocked(function () use ($import, $importId): void {
            $sourceFile = $import->getFilePath();
            $this->importBatchRunItemRepository->deleteByImportId($importId);
            $this->em->remove($import);
            $this->em->flush();

            // A file shared with other imports stays until the last of them goes (#2648).
            if (!$this->fileSharing->isUsedByOthers($sourceFile, $importId)) {
                $this->relatedDataCleanup->deleteSourceFile($sourceFile, $importId);
            }
        });

        return $deferredRefresh;
    }
}
