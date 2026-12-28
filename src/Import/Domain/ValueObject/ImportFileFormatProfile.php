<?php

declare(strict_types=1);

namespace App\Import\Domain\ValueObject;

/**
 * Format facts of an import's source file, stored on `import.format_profile` (#1993).
 *
 * Collected while the structure check reads the file before a run, so every run (and every reprocess) writes it
 * again. It describes which IVENA export variant a hospital delivers; it has no effect on the import itself, on
 * statistics or on data quality.
 *
 * - `record_endings`: how the header and data records end (`crlf`, `lf`, `cr`); a last record without a line
 *   break is not counted. Line breaks inside quoted fields are counted separately in `line_breaks_in_fields`.
 * - `quoted_fields` / `unquoted_fields`: fields of the header and the data records that start with a quote.
 * - `longest_record`: record number of the longest record, the header is record 1 (as in reject line numbers).
 * - `unknown_columns`: normalized header names that the importer of the type does not read.
 * - `grouped_records`: closure records with several departments in one record (one value per line, #1003);
 *   null for other import types.
 * - `repaired_records`: closure records joined from the pieces of a torn record (#3492); 0 in profiles stored before.
 *
 * @psalm-type ImportFileFormatProfileData = array{
 *     version: int,
 *     encoding: string,
 *     byte_order_mark: bool,
 *     record_endings: array{crlf: int, lf: int, cr: int},
 *     line_breaks_in_fields: int,
 *     quoted_fields: int,
 *     unquoted_fields: int,
 *     records: int,
 *     multi_line_records: int,
 *     max_lines_per_record: int,
 *     longest_record_bytes: int,
 *     longest_record: int|null,
 *     header_columns: int,
 *     records_with_other_column_count: int,
 *     unknown_columns: list<string>,
 *     grouped_records: int|null,
 *     repaired_records: int,
 * }
 */
final readonly class ImportFileFormatProfile
{
    public const int VERSION = 1;

    public const string LINE_ENDING_CRLF = 'crlf';
    public const string LINE_ENDING_LF = 'lf';
    public const string LINE_ENDING_CR = 'cr';
    public const string LINE_ENDING_MIXED = 'mixed';
    public const string LINE_ENDING_NONE = 'none';

    public const string QUOTING_ALL = 'all';
    public const string QUOTING_PARTIAL = 'partial';
    public const string QUOTING_NONE = 'none';

    public const string CLOSURE_LAYOUT_FLAT = 'flat';
    public const string CLOSURE_LAYOUT_GROUPED = 'grouped';

    /**
     * @param array{crlf: int, lf: int, cr: int} $recordEndings
     * @param list<string>                       $unknownColumns
     */
    public function __construct(
        public string $encoding,
        public bool $byteOrderMark,
        public array $recordEndings,
        public int $lineBreaksInFields,
        public int $quotedFields,
        public int $unquotedFields,
        public int $records,
        public int $multiLineRecords,
        public int $maxLinesPerRecord,
        public int $longestRecordBytes,
        public ?int $longestRecord,
        public int $headerColumns,
        public int $recordsWithOtherColumnCount,
        public array $unknownColumns,
        public ?int $groupedRecords,
        public int $repairedRecords = 0,
    ) {
        foreach ([$lineBreaksInFields, $quotedFields, $unquotedFields, $records, $multiLineRecords, $maxLinesPerRecord, $longestRecordBytes, $headerColumns, $recordsWithOtherColumnCount, $groupedRecords ?? 0, $repairedRecords, ...array_values($recordEndings)] as $count) {
            if ($count < 0) {
                throw new \InvalidArgumentException('Format profile counts must not be negative.');
            }
        }
    }

    /**
     * How records end: one style, `mixed` when several occur, `none` for a file without line breaks.
     */
    public function lineEnding(): string
    {
        $used = array_keys(array_filter($this->recordEndings, static fn (int $count): bool => $count > 0));

        return match (\count($used)) {
            0 => self::LINE_ENDING_NONE,
            1 => $used[0],
            default => self::LINE_ENDING_MIXED,
        };
    }

    public function quoting(): string
    {
        if (0 === $this->quotedFields) {
            return self::QUOTING_NONE;
        }

        return 0 === $this->unquotedFields ? self::QUOTING_ALL : self::QUOTING_PARTIAL;
    }

    /**
     * `flat` or `grouped` for closure files, null for other import types.
     */
    public function closureLayout(): ?string
    {
        if (null === $this->groupedRecords) {
            return null;
        }

        return $this->groupedRecords > 0 ? self::CLOSURE_LAYOUT_GROUPED : self::CLOSURE_LAYOUT_FLAT;
    }

    /**
     * The facts that tell export variants apart, without counts that differ from file to file.
     */
    public function variant(): string
    {
        $parts = [
            $this->encoding.($this->byteOrderMark ? ' with BOM' : ''),
            'line endings '.strtoupper($this->lineEnding()),
            'quoting '.$this->quoting(),
            $this->multiLineRecords > 0 ? 'multi-line records' : 'single-line records',
        ];
        $layout = $this->closureLayout();
        if (null !== $layout) {
            $parts[] = $layout;
        }
        $parts[] = \sprintf('%d columns', $this->headerColumns);
        if ([] !== $this->unknownColumns) {
            $parts[] = 'unknown: '.implode(', ', $this->unknownColumns);
        }

        return implode(' | ', $parts);
    }

    /**
     * @return ImportFileFormatProfileData
     */
    public function toArray(): array
    {
        return [
            'version' => self::VERSION,
            'encoding' => $this->encoding,
            'byte_order_mark' => $this->byteOrderMark,
            'record_endings' => $this->recordEndings,
            'line_breaks_in_fields' => $this->lineBreaksInFields,
            'quoted_fields' => $this->quotedFields,
            'unquoted_fields' => $this->unquotedFields,
            'records' => $this->records,
            'multi_line_records' => $this->multiLineRecords,
            'max_lines_per_record' => $this->maxLinesPerRecord,
            'longest_record_bytes' => $this->longestRecordBytes,
            'longest_record' => $this->longestRecord,
            'header_columns' => $this->headerColumns,
            'records_with_other_column_count' => $this->recordsWithOtherColumnCount,
            'unknown_columns' => $this->unknownColumns,
            'grouped_records' => $this->groupedRecords,
            'repaired_records' => $this->repairedRecords,
        ];
    }

    /**
     * Reads a stored profile. Unknown versions and malformed data yield null, which the detail page shows like a
     * profile that was not recorded yet.
     */
    public static function fromArray(mixed $data): ?self
    {
        if (!\is_array($data) || self::VERSION !== ($data['version'] ?? null)) {
            return null;
        }

        $endings = $data['record_endings'] ?? null;
        $unknown = $data['unknown_columns'] ?? null;
        if (!\is_array($endings) || !\is_array($unknown) || !\is_string($data['encoding'] ?? null) || !\is_bool($data['byte_order_mark'] ?? null)) {
            return null;
        }
        $recordEndings = [];
        foreach ([self::LINE_ENDING_CRLF, self::LINE_ENDING_LF, self::LINE_ENDING_CR] as $key) {
            if (!\is_int($endings[$key] ?? null)) {
                return null;
            }
            $recordEndings[$key] = $endings[$key];
        }
        $unknownColumns = [];
        foreach ($unknown as $column) {
            if (!\is_string($column)) {
                return null;
            }
            $unknownColumns[] = $column;
        }
        $ints = [];
        foreach (['line_breaks_in_fields', 'quoted_fields', 'unquoted_fields', 'records', 'multi_line_records', 'max_lines_per_record', 'longest_record_bytes', 'header_columns', 'records_with_other_column_count'] as $key) {
            if (!\is_int($data[$key] ?? null)) {
                return null;
            }
            $ints[$key] = $data[$key];
        }
        $longest = $data['longest_record'] ?? null;
        $grouped = $data['grouped_records'] ?? null;
        $repaired = $data['repaired_records'] ?? 0;
        if ((null !== $longest && !\is_int($longest)) || (null !== $grouped && !\is_int($grouped)) || !\is_int($repaired)) {
            return null;
        }

        try {
            return new self(
                $data['encoding'],
                $data['byte_order_mark'],
                $recordEndings,
                $ints['line_breaks_in_fields'],
                $ints['quoted_fields'],
                $ints['unquoted_fields'],
                $ints['records'],
                $ints['multi_line_records'],
                $ints['max_lines_per_record'],
                $ints['longest_record_bytes'],
                $longest,
                $ints['header_columns'],
                $ints['records_with_other_column_count'],
                $unknownColumns,
                $grouped,
                $repaired,
            );
        } catch (\InvalidArgumentException) {
            return null;
        }
    }
}
