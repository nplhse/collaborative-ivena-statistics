<?php

declare(strict_types=1);

namespace App\Import\Application\Structure;

/**
 * Joins a closure record that a multi-line remark tore into several records (#3492).
 *
 * IVENA escapes quotes inside a remark as `\"`. A spreadsheet program can read such a quote as the end of the field:
 * when it saves the file again, every further line of the remark (`<br />…`) is a record of its own. The last of them
 * also holds the columns that follow the remark.
 */
final readonly class TornClosureRecord
{
    /** Pieces read ahead for one record, so a damaged file is not collected in memory. */
    public const int MAX_PIECES = 500;

    private const array REMARKS = ['bemerkung', 'krankenhausinterne_bemerkung'];

    private const string TIMESTAMP = '/^\d{2}\.\d{2}\.\d{4} \d{2}:\d{2}(:\d{2})?$/';

    /**
     * @param list<int> $remarkColumns
     * @param list<int> $timestampColumns
     */
    private function __construct(
        private int $columns,
        private array $remarkColumns,
        private array $timestampColumns,
        private int $typeColumn,
    ) {
    }

    /**
     * @param array<int, string> $header normalized header names
     *
     * @return self|null null when the file is no closure export with the columns needed to check the joined record
     */
    public static function forHeader(array $header): ?self
    {
        $index = array_flip($header);
        $remarks = array_values(array_intersect_key($index, array_flip(self::REMARKS)));
        if ([] === $remarks || !isset($index['datum_schliessungs_beginn'], $index['eingetragen_am'], $index['geaendert_am'], $index['typ'])) {
            return null;
        }

        return new self(\count($header), $remarks, [$index['eingetragen_am'], $index['geaendert_am']], $index['typ']);
    }

    /**
     * Whether a record is a piece of a torn remark: its first column, the supply area, starts with the line break tag.
     *
     * @param array<array-key, string> $record
     */
    public static function isPiece(array $record): bool
    {
        return str_starts_with($record[array_key_first($record) ?? 0] ?? '', '<br');
    }

    /**
     * @param non-empty-list<list<string>> $records the record and its pieces in file order
     *
     * @return list<string>|null null when the pieces do not fit without doubt
     */
    public function join(array $records): ?array
    {
        $record = array_shift($records);
        $last = array_pop($records);
        $remark = array_find_key(array_reverse($record, true), static fn (string $cell): bool => '' !== $cell);
        if (null === $last || !\in_array($remark, $this->remarkColumns, true)) {
            return null;
        }

        $lines = [$record[$remark]];
        foreach ($records as $piece) {
            if ('' !== implode('', \array_slice($piece, 1))) {
                return null;
            }
            $lines[] = $piece[0];
        }
        $lines[] = $last[0];

        $joined = [...\array_slice($record, 0, $remark), implode("\n", $lines), ...\array_slice($last, 1)];
        if ('' !== implode('', \array_slice($joined, $this->columns))) {
            return null;
        }
        $joined = \array_slice(array_pad($joined, $this->columns, ''), 0, $this->columns);

        $timestampsFit = array_all($this->timestampColumns, static fn (int $column): bool => 1 === preg_match(self::TIMESTAMP, $joined[$column]));

        return $timestampsFit && '' !== $joined[$this->typeColumn] ? $joined : null;
    }
}
