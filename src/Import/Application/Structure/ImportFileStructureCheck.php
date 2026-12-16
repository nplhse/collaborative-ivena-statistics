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
 *
 * The same read collects the format profile of the file (#1993), whether the check passes or not.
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

    /**
     * Normalized headers the importer of the type reads besides the required ones (mappers, dispatch area source,
     * row type detection).
     */
    private const array OPTIONAL_HEADERS = [
        ImportType::ALLOCATION->value => [
            'zuweisung_durch',
            'schockraum',
            'herzkatheter',
            'reanimation',
            'beatmet',
            'schock',
            'schwanger',
            'arztbegleitet',
            'arbeits_wege_schulunfall',
            'transportmittel',
            'fachbereich_war_abgemeldet',
            'anlass',
            'sekundaeranlass',
            'ansteckungsfaehig',
            'neben_pzc',
            'neben_pzc_text',
            'airway',
            'breathing',
            'circulation',
            'disability',
            'enr',
            'freitext',
            'dringlichkeit',
            'manv',
            'manv_id',
        ],
        ImportType::CLOSURE->value => [
            'schliessungseinheit',
            'gruppen_schliessungs_id',
            'bemerkung',
            'krankenhausinterne_bemerkung',
        ],
    ];

    /**
     * Normalized headers of IVENA exports that the importer leaves out on purpose (import-pipeline.md and
     * closure-import.md, "Ignored columns"). They are neither read nor unknown, so the format profile does not list
     * them. Any column that is neither read nor listed here is an unknown column of the format profile (#2331).
     */
    private const array KNOWN_IGNORED_HEADERS = [
        ImportType::ALLOCATION->value => [
            // Hospital address and supply area
            'krankenhaus',
            'khs_versorgungsgebiet',
            // Derived calendar fields
            'datum',
            'uhrzeit',
            'erstellungsdatum',
            'tag_erstellungsdatum',
            'wochentag_erstellungsdatum',
            'monat_erstellungsdatum',
            'monatsname_erstellungsdatum',
            'jahr_erstellungsdatum',
            'stunde_erstellungsdatum',
            'minute_erstellungsdatum',
            'tag_eintreffzeit',
            'wochentag_eintreffzeit',
            'monat_eintreffzeit',
            'monatsname_eintreffzeit',
            'jahr_eintreffzeit',
            'stunde_eintreffzeit',
            'minute_eintreffzeit',
            // Facility, practice and accessibility fields
            'art_der_einrichtung',
            'typ',
            'partnerpraxisnummer',
            'praxis_typ',
            'praxis_art',
            'praxis_kooperationsform',
            'praxis_oeffnungszeiten',
            'barrierefreiheit',
            'bemerkungen_zu_barrierefreiheit',
            'mehrsprachigkeit',
            // Identifiers and personal references, never read
            'disponent',
            'funkrufname',
            'funkrufname_leitstelle',
            'kfz_kennzeichen',
            'kis_nr',
            'leitstelle_tel',
            'vak_nr',
            'vak_nr_leitstelle',
            'plt_nr',
            'transportnummer',
            'masterfall_id',
            'smed_url',
            // Process and clinical fields that no analysis uses yet
            'fms_status_0',
            'fms_status_3',
            'fms_status_4',
            'fms_status_7',
            'fms_status_8',
            'transportbereit',
            'transportprioritaet',
            'patientenankunft',
            'bestaetigt_am',
            'alarmierungsbestaetigung',
            'qualifiziert_gesichtet',
            'assessment_vorhanden',
            'pzc_synonym',
            'pzc_text',
            'manv_abschnitt',
            'manv_patientenablage_zeitpunkt',
            'arztbegleitung_notwendig',
            'arztbegleitung_erforderlich',
            'gewichtsklasse',
            'polizeibegleitet',
            'patienten_uebergabepunkt_puep',
            'schockraum_2',
            'schockraum_art',
        ],
        ImportType::CLOSURE->value => [
            // Hospital address and supply area
            'krankenhaus',
            'khs_versorgungsgebiet',
            // Derived calendar fields
            'tag_schliessungs_beginn',
            'wochentag_schliessungs_beginn',
            'monat_schliessungs_beginn',
            'monatsname_schliessungs_beginn',
            'jahr_schliessungs_beginn',
            'tag_schliessungs_ende',
            'wochentag_schliessungs_ende',
            'monat_schliessungs_ende',
            'monatsname_schliessungs_ende',
            'jahr_schliessungs_ende',
            // Facility, practice and accessibility fields
            'art_der_einrichtung',
            'partnerpraxisnummer',
            'praxis_typ',
            'praxis_art',
            'praxis_kooperationsform',
            'praxis_oeffnungszeiten',
            'barrierefreiheit',
            'bemerkungen_zu_barrierefreiheit',
            'mehrsprachigkeit',
            // Who entered or changed the closure
            'eingetragen_von',
            'geaendert_von',
        ],
    ];

    /** Closure columns that a grouped export fills with one value per line (#1003). */
    private const array CLOSURE_LIST_HEADERS = ['fachgebiet', 'fachbereich', 'behandlungsdringlichkeit'];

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

    /**
     * Reads the file once: the structure problem, if any, and the format profile.
     */
    public function inspect(string $path, ImportType $type): ImportFileStructureResult
    {
        $collector = new FileFormatProfileCollector();
        try {
            $reader = $this->rowReaderFactory->createFromCsvFile($path, $collector);
        } catch (\RuntimeException) {
            // No readable header: the regular run reports the file as invalid or empty.
            return new ImportFileStructureResult(null, null);
        }

        $header = $reader->header() ?? [];
        $missing = array_values(array_diff(self::requiredHeaders($type), $header));
        $listColumns = ImportType::CLOSURE === $type ? array_keys(array_intersect($header, self::CLOSURE_LIST_HEADERS)) : [];

        $columns = \count($header);
        $records = 0;
        $mismatched = 0;
        $firstMismatched = null;
        $grouped = 0;
        foreach ($reader->rows() as $row) {
            ++$records;
            if (\count($row) !== $columns) {
                ++$mismatched;
                $firstMismatched ??= $records + 1;
            }
            if (array_any($listColumns, static fn (int $index): bool => str_contains($row[$index] ?? '', "\n"))) {
                ++$grouped;
            }
        }

        $known = [...self::requiredHeaders($type), ...self::OPTIONAL_HEADERS[$type->value] ?? [], ...self::KNOWN_IGNORED_HEADERS[$type->value] ?? []];
        $profile = $collector->profile(
            $columns,
            $mismatched,
            array_values(array_diff($header, $known)),
            ImportType::CLOSURE === $type ? $grouped : null,
        );

        $tooManyMismatched = $mismatched >= self::MISMATCH_MIN && (float) $mismatched >= self::MISMATCH_SHARE * (float) $records;
        if ([] === $missing && !$tooManyMismatched) {
            return new ImportFileStructureResult(null, $profile);
        }

        return new ImportFileStructureResult(new ImportFileStructureProblem($missing, $records, $columns, $mismatched, $firstMismatched), $profile);
    }
}
