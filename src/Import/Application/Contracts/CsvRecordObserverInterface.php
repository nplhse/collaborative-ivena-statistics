<?php

declare(strict_types=1);

namespace App\Import\Application\Contracts;

/**
 * Sees the raw text of a CSV file while a row reader reads it, so facts about the file format can be collected in the
 * same pass (#1993). The text is UTF-8 (after any conversion from ISO-8859-1 or CP850) and keeps its line breaks.
 */
interface CsvRecordObserverInterface
{
    /**
     * Called once when the file is opened.
     *
     * @param string $encoding      the encoding the reader converts from (`UTF-8`, `ISO-8859-1` or `CP850`)
     * @param bool   $byteOrderMark whether the file starts with a UTF-8 byte order mark
     */
    public function fileOpened(string $encoding, bool $byteOrderMark): void;

    /**
     * The header record, with its line break at the end.
     */
    public function headerRead(string $raw): void;

    /**
     * One data record the reader returns (blank records are skipped), with its line breaks.
     *
     * @param int $physicalLines number of physical lines the record spans
     */
    public function recordRead(string $raw, int $physicalLines): void;

    /**
     * The record read last was joined from the pieces of a torn record (#3492).
     */
    public function recordRepaired(): void;
}
