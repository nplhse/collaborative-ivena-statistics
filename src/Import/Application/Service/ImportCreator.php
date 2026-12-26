<?php

declare(strict_types=1);

namespace App\Import\Application\Service;

use App\Import\Application\Exception\ImportSourceFileNotFoundException;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Enum\ImportRunTrigger;
use App\Import\Domain\Enum\ImportType;
use App\Shared\Infrastructure\Audit\AuditContext;
use Doctrine\ORM\EntityManagerInterface;

/** Stores a new import with the audit action `import.created` and starts its first run. */
final readonly class ImportCreator
{
    public const string DISCARDED_LOG_EVENT = 'import.upload.duplicate_discarded';

    public function __construct(
        private EntityManagerInterface $em,
        private AuditContext $auditContext,
        private ImportStartDispatcher $startDispatcher,
        private ImportFileSharing $fileSharing,
        private ImportFileStorage $fileStorage,
    ) {
    }

    /**
     * Creates the import of an uploaded file. When a file with the same content is already stored, the import uses that
     * file and the upload is deleted, but only after the import is saved (#2648, #3275). Changes the caller made to
     * other entities are flushed together with the import.
     *
     * @return int the id of the stored import
     */
    public function createFromUpload(Import $import): int
    {
        $this->fileSharing->whileLocked(function () use ($import): void {
            $uploadedPath = $import->getFilePath();
            $type = $import->getType();
            $checksum = $import->getFileChecksum();
            $stored = !$type instanceof ImportType || null === $checksum ? null : $this->fileSharing->findStoredFile($type, $checksum);
            if (null !== $stored) {
                $import->setFilePath($stored['path']);
            }

            $this->save($import, []);

            if (null !== $stored) {
                $this->fileStorage->delete($uploadedPath, self::DISCARDED_LOG_EVENT, $stored['importId']);
            }
        });

        return $this->start($import);
    }

    /**
     * Creates an import that uses the stored file of another import. Changes the caller made to other entities are
     * flushed together with the import.
     *
     * @return int the id of the stored import
     *
     * @throws ImportSourceFileNotFoundException when the file is gone by now; nothing is saved
     */
    public function createFromStoredFile(Import $import, int $sourceImportId): int
    {
        $this->fileSharing->whileLocked(function () use ($import, $sourceImportId): void {
            if (!$this->fileStorage->exists($import->getFilePath())) {
                throw new ImportSourceFileNotFoundException($sourceImportId);
            }

            $this->save($import, ['source_import_id' => $sourceImportId]);
        });

        return $this->start($import);
    }

    /** @param array<string, mixed> $auditMetadata */
    private function save(Import $import, array $auditMetadata): void
    {
        $this->em->persist($import);
        $this->auditContext->beginIntent('import.created', $auditMetadata);
        try {
            $this->em->flush();
        } finally {
            $this->auditContext->endIntent();
        }
    }

    /** Runs outside the lock: with a synchronous transport the whole import is processed here. */
    private function start(Import $import): int
    {
        $importId = $import->getId() ?? throw new \LogicException('Persisted Import entity has no ID.');
        $this->startDispatcher->dispatch($importId, $import->getCreatedBy()?->getId(), ImportRunTrigger::Upload);

        return $importId;
    }
}
