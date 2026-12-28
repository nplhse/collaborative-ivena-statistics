<?php

declare(strict_types=1);

namespace App\Import\Application\ShortName;

use App\Allocation\Application\Hospital\ShortName\ShortNameObservation;
use App\Allocation\Domain\Entity\HospitalShortName;
use App\Import\Application\Contracts\ImportSourceFileReaderInterface;
use App\Import\Application\Exception\ImportFilePathOutsideBaseException;
use App\Import\Application\Factory\RowReaderFactory;
use App\Import\Application\Service\ImportFileStorage;
use App\Import\Application\Structure\TornClosureRecord;
use App\Import\Domain\Enum\ImportType;

/**
 * Reads the stored allocation and closure files with the import's CSV reader and counts the hospital short names
 * (column "Krankenhaus-Kurzname") per hospital the files were imported for (#2646). Reads only.
 */
final readonly class ImportShortNameCollector
{
    public const string COLUMN = 'krankenhaus_kurzname';

    public function __construct(
        private ImportSourceFileReaderInterface $sourceFiles,
        private ImportFileStorage $fileStorage,
        private RowReaderFactory $rowReaderFactory,
    ) {
    }

    public function collect(): ImportShortNameCollection
    {
        /** @var array<int, array<string, array{name: string, imports: int, rows: int}>> $counts */
        $counts = [];
        $filesRead = 0;
        $filesMissing = 0;
        $files = [];

        foreach ($this->sourceFiles->sourceFiles([ImportType::ALLOCATION, ImportType::CLOSURE]) as $file) {
            $path = $this->existingPath($file['file_path']);
            if (null === $path) {
                ++$filesMissing;
                continue;
            }

            ++$filesRead;
            $hospitalId = $file['hospital_id'];
            $names = $this->countNames($path);
            $files[] = new StoredFileShortNames(
                $file['id'],
                $hospitalId,
                $file['type'],
                array_keys($file['short_name_report']->otherHospitalRows ?? []),
                array_map(static fn (array $found): int => $found['rows'], $names),
            );
            foreach ($names as $key => $found) {
                $entry = $counts[$hospitalId][$key] ?? ['name' => $found['name'], 'imports' => 0, 'rows' => 0];
                ++$entry['imports'];
                $entry['rows'] += $found['rows'];
                $counts[$hospitalId][$key] = $entry;
            }
        }

        $observations = [];
        foreach ($counts as $hospitalId => $names) {
            foreach ($names as $entry) {
                $observations[] = new ShortNameObservation($hospitalId, $entry['name'], $entry['imports'], $entry['rows']);
            }
        }

        return new ImportShortNameCollection($observations, $filesRead, $filesMissing, $files);
    }

    /**
     * @return array<string, array{name: string, rows: int}> by normalized name
     */
    private function countNames(string $path): array
    {
        $names = [];
        foreach ($this->rowReaderFactory->createFromCsvFile($path)->rowsAssoc() as $row) {
            $raw = $row[self::COLUMN] ?? null;
            if (!\is_string($raw) || TornClosureRecord::isPiece($row)) {
                continue;
            }

            $key = HospitalShortName::normalize($raw);
            if ('' === $key) {
                continue;
            }

            $names[$key] ??= ['name' => trim($raw), 'rows' => 0];
            ++$names[$key]['rows'];
        }

        return $names;
    }

    private function existingPath(string $storedPath): ?string
    {
        try {
            $path = $this->fileStorage->resolve($storedPath);
        } catch (ImportFilePathOutsideBaseException) {
            return null;
        }

        return is_file($path) ? $path : null;
    }
}
