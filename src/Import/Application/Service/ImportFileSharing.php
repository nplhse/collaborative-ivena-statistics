<?php

declare(strict_types=1);

namespace App\Import\Application\Service;

use App\Import\Domain\Entity\Import;
use App\Import\Domain\Enum\ImportType;
use App\Import\Infrastructure\Repository\ImportRepository;

/**
 * Imports with the same file content share one stored file (#2648, ADR 055). An allocation or closure upload whose
 * content (SHA-256) is already stored for an import of the same type refers to that file, and the new upload is
 * discarded. A stored file is used by every import with its path whose raw data has not been removed; it is deleted
 * only when none of them is left.
 */
final readonly class ImportFileSharing
{
    /** Encounter files are deleted by their own rules (ADR 026) and never shared. */
    private const array SHARED_TYPES = [ImportType::ALLOCATION, ImportType::CLOSURE];

    public const string DISCARDED_LOG_EVENT = 'import.upload.duplicate_discarded';

    /** @psalm-suppress PossiblyUnusedMethod Autowired. */
    public function __construct(
        private ImportRepository $imports,
        private ImportFileStorage $fileStorage,
    ) {
    }

    /**
     * The stored path a new import of this type uses: the path of a stored file with the same content, or the
     * uploaded path when there is none. A reused file makes the upload redundant, so it is deleted.
     */
    public function storedPathFor(ImportType $type, string $uploadedPath, string $checksum): string
    {
        if (!\in_array($type, self::SHARED_TYPES, true)) {
            return $uploadedPath;
        }

        foreach ($this->imports->findStoredFilesWithChecksum($type, $checksum) as $importId => $path) {
            if ($path === $uploadedPath || !$this->fileStorage->exists($path)) {
                continue;
            }

            $this->fileStorage->delete($uploadedPath, self::DISCARDED_LOG_EVENT, $importId);

            return $path;
        }

        return $uploadedPath;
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
