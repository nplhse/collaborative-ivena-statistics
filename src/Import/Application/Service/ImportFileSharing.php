<?php

declare(strict_types=1);

namespace App\Import\Application\Service;

use App\Import\Domain\Entity\Import;
use App\Import\Domain\Enum\ImportType;
use App\Import\Infrastructure\Repository\ImportRepository;
use Symfony\Component\Lock\LockFactory;

/**
 * Imports with the same file content share one stored file (#2648, ADR 055). When the worker processes an allocation or
 * closure import whose content (SHA-256) is already stored for an older import of the same type, the import refers to
 * that file from then on, and its own file is deleted. A stored file is used by every import with its path whose raw data has not been removed; it is deleted
 * only when none of them is left.
 */
final readonly class ImportFileSharing
{
    /** Encounter files are deleted by their own rules (ADR 026) and never shared. */
    private const array SHARED_TYPES = [ImportType::ALLOCATION, ImportType::CLOSURE];

    private const string LOCK = 'import-source-files';

    public function __construct(
        private ImportRepository $imports,
        private ImportFileStorage $fileStorage,
        private LockFactory $lockFactory,
    ) {
    }

    /**
     * Runs an operation that creates or removes a use of a stored file. Only one such operation runs at a time, so the
     * check for other users, the database change and the deletion of the file belong together. The others wait. The
     * operation must not call this method again, because it would wait for itself.
     *
     * @template T
     *
     * @param \Closure(): T $operation
     *
     * @return T
     */
    public function whileLocked(\Closure $operation): mixed
    {
        $lock = $this->lockFactory->createLock(self::LOCK, null);
        $lock->acquire(true);
        try {
            return $operation();
        } finally {
            $lock->release();
        }
    }

    /**
     * Lets the import use the stored file of an older import with the same content and deletes its own copy. The worker
     * calls it, not the upload: a user must not wait for the lock (#3275). Only older imports count, so of two equal
     * uploads the first file stays.
     */
    public function useFileOfOlderImport(Import $import): void
    {
        $type = $import->getType();
        $checksum = $import->getFileChecksum();
        if (!\in_array($type, self::SHARED_TYPES, true) || null === $checksum) {
            return;
        }

        $this->whileLocked(function () use ($import, $type, $checksum): void {
            $importId = (int) $import->getId();
            $ownPath = $import->getFilePath();
            $sharedPath = $this->findFileOfOlderImport($type, $checksum, $importId);
            if (null === $sharedPath || $sharedPath === $ownPath) {
                return;
            }

            $this->imports->updateFilePath($import, $sharedPath);
            if (!$this->isUsedByOthers($ownPath, $importId)) {
                $this->fileStorage->delete($ownPath, 'import.upload.duplicate_discarded', $importId);
            }
        });
    }

    private function findFileOfOlderImport(ImportType $type, string $checksum, int $importId): ?string
    {
        foreach ($this->imports->findStoredFilesWithChecksum($type, $checksum, $importId) as $path) {
            if ($this->fileStorage->exists($path)) {
                return $path;
            }
        }

        return null;
    }

    /**
     * The other imports that use the stored file of this import, oldest first.
     *
     * @return list<Import>
     */
    public function otherImports(Import $import): array
    {
        $path = $import->getFilePath();
        if (null === $path || '' === $path) {
            return [];
        }

        $ids = $this->imports->findIdsUsingFile($path, [(int) $import->getId()]);

        return [] === $ids ? [] : $this->imports->findBy(['id' => $ids], ['id' => 'ASC']);
    }

    /** Whether an import other than the given ones still uses the stored file at this path. */
    public function isUsedByOthers(?string $path, int $importId, int ...$moreImportIds): bool
    {
        if (null === $path || '' === $path) {
            return false;
        }

        return [] !== $this->imports->findIdsUsingFile($path, [$importId, ...array_values($moreImportIds)]);
    }
}
