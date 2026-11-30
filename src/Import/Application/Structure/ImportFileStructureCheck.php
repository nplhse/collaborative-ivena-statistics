<?php

declare(strict_types=1);

namespace App\Import\Application\Structure;

use App\Import\Application\Factory\RowReaderFactory;
use App\Import\Domain\Enum\ImportType;

/**
 * Structural pre-check of an allocation or closure source file before its rows are mapped (#1005).
 *
 * A file the importer does not understand would otherwise turn into thousands of meaningless rejects: the reader
 * pads or cuts every record to the header length. The check fails when a required column is missing or when at least {@see self::MISMATCH_SHARE} of the records (and at least {@see self::MISMATCH_MIN}
 * records) have another column count than the header. Single broken records still become rejects as before.
 */
final readonly class ImportFileStructureCheck
{
    public const float MISMATCH_SHARE = 0.1;

    public const int MISMATCH_MIN = 10;

    /**
     * Normalized headers the mappers need for required values; present in every allocation and closure export on the
     * production mirror (2026-11-30).
     */
    private const array REQUIRED_HEADERS = [
        ImportType::ALLOCATION->value => [
            'krankenhaus_kurzname',
            'versorgungsbereich',
            'datum_erstellungsdatum',
            'uhrzeit_erstellungsdatum',
            'datum_eintreffzeit',
            'uhrzeit_eintreffzeit',
            'geschlecht',
            'alter',
            'pzc',
            'pzc_und_text',
            'fachgebiet',
            'fachbereich',
            'grund',
        ],
        ImportType::CLOSURE->value => [
            'krankenhaus_kurzname',
            'fachgebiet',
            'fachbereich',
            'behandlungsdringlichkeit',
            'grund',
            'typ',
            'datum_schliessungs_beginn',
            'uhrzeit_schliessungs_beginn',
            'datum_schliessungs_ende',
            'uhrzeit_schliessungs_ende',
            'schliessungs_dauer_minuten',
            'eingetragen_am',
            'geaendert_am',
        ],
    ];

    /** @psalm-suppress PossiblyUnusedMethod Wired by Symfony DI. */
    public function __construct(
        private RowReaderFactory $rowReaderFactory,
    ) {
    }

    /**
     * @return list<string> normalized headers the import type requires
     */
    public static function requiredHeaders(ImportType $type): array
    {
        return self::REQUIRED_HEADERS[$type->value] ?? [];
    }

    public function check(string $path, ImportType $type): ?ImportFileStructureProblem
    {
        try {
            $reader = $this->rowReaderFactory->createFromCsvFile($path);
        } catch (\RuntimeException) {
            // No readable header: the regular run reports the file as invalid or empty.
            return null;
        }

        $header = $reader->header() ?? [];
        $missing = array_values(array_diff(self::requiredHeaders($type), $header));

        $columns = \count($header);
        $records = 0;
        $mismatched = 0;
        $firstMismatched = null;
        foreach ($reader->rows() as $row) {
            ++$records;
            if (\count($row) !== $columns) {
                ++$mismatched;
                $firstMismatched ??= $records + 1;
            }
        }

        $tooManyMismatched = $mismatched >= self::MISMATCH_MIN && (float) $mismatched >= self::MISMATCH_SHARE * (float) $records;
        if ([] === $missing && !$tooManyMismatched) {
            return null;
        }

        return new ImportFileStructureProblem($missing, $records, $columns, $mismatched, $firstMismatched);
    }
}
