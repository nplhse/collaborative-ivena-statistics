<?php

declare(strict_types=1);

namespace App\Import\Application\Structure;

use App\Import\Application\Contracts\CsvRecordObserverInterface;
use App\Import\Domain\ValueObject\ImportFileFormatProfile;

/**
 * Collects the raw format facts of one CSV file while {@see ImportFileStructureCheck} reads it (#1993): encoding and
 * byte order mark, how records end, line breaks inside fields, quoting, and records that span several lines.
 *
 * Quoting: a field counts as quoted when it starts with the enclosure. It ends at the first run of enclosures that is
 * followed by the delimiter or the end of the record, so the unescaped inner quotes of some IVENA exports
 * (`"STEMI "OMI""`) do not split it.
 */
final class FileFormatProfileCollector implements CsvRecordObserverInterface
{
    private string $encoding = 'UTF-8';

    private bool $byteOrderMark = false;

    /** @var array{crlf: int, lf: int, cr: int} */
    private array $recordEndings = ['crlf' => 0, 'lf' => 0, 'cr' => 0];

    private int $lineBreaksInFields = 0;

    private int $quotedFields = 0;

    private int $unquotedFields = 0;

    private int $records = 0;

    private int $multiLineRecords = 0;

    private int $maxLinesPerRecord = 0;

    private int $longestRecordBytes = 0;

    private int $repairedRecords = 0;

    /** Record number of the longest data record; the header is record 1. */
    private ?int $longestRecord = null;

    public function __construct(
        private readonly string $delimiter = ';',
        private readonly string $enclosure = '"',
    ) {
    }

    #[\Override]
    public function fileOpened(string $encoding, bool $byteOrderMark): void
    {
        $this->encoding = $encoding;
        $this->byteOrderMark = $byteOrderMark;
    }

    #[\Override]
    public function headerRead(string $raw): void
    {
        $this->countFields($this->withoutEnding($raw));
    }

    #[\Override]
    public function recordRead(string $raw, int $physicalLines): void
    {
        ++$this->records;
        $content = $this->withoutEnding($raw);
        $this->countFields($content);

        if ($physicalLines > 1) {
            ++$this->multiLineRecords;
        }
        $this->maxLinesPerRecord = max($this->maxLinesPerRecord, $physicalLines);

        $bytes = \strlen($content);
        if ($bytes > $this->longestRecordBytes) {
            $this->longestRecordBytes = $bytes;
            $this->longestRecord = $this->records + 1;
        }
    }

    #[\Override]
    public function recordRepaired(): void
    {
        ++$this->repairedRecords;
    }

    /**
     * @param list<string> $unknownColumns
     */
    public function profile(int $headerColumns, int $recordsWithOtherColumnCount, array $unknownColumns, ?int $groupedRecords): ImportFileFormatProfile
    {
        return new ImportFileFormatProfile(
            $this->encoding,
            $this->byteOrderMark,
            $this->recordEndings,
            $this->lineBreaksInFields,
            $this->quotedFields,
            $this->unquotedFields,
            $this->records,
            $this->multiLineRecords,
            $this->maxLinesPerRecord,
            $this->longestRecordBytes,
            $this->longestRecord,
            $headerColumns,
            $recordsWithOtherColumnCount,
            $unknownColumns,
            $groupedRecords,
            $this->repairedRecords,
        );
    }

    /**
     * Counts the line break at the end of the record and returns the record without it; line breaks left inside
     * count as line breaks in fields.
     */
    private function withoutEnding(string $raw): string
    {
        $key = match (true) {
            str_ends_with($raw, "\r\n") => 'crlf',
            str_ends_with($raw, "\n") => 'lf',
            str_ends_with($raw, "\r") => 'cr',
            default => null,
        };
        if (null !== $key) {
            ++$this->recordEndings[$key];
            $raw = substr($raw, 0, 'crlf' === $key ? -2 : -1);
        }

        $crlf = substr_count($raw, "\r\n");
        $this->lineBreaksInFields += $crlf + (substr_count($raw, "\n") - $crlf) + (substr_count($raw, "\r") - $crlf);

        return $raw;
    }

    private function countFields(string $record): void
    {
        $length = \strlen($record);
        $position = 0;
        while (true) {
            if ($position < $length && $this->enclosure === $record[$position]) {
                ++$this->quotedFields;
                $position = $this->endOfQuotedField($record, $position + 1, $length);
            } else {
                ++$this->unquotedFields;
                $next = strpos($record, $this->delimiter, $position);
                $position = false === $next ? $length : $next;
            }

            // $position is at a delimiter or at the end of the record.
            if ($position >= $length) {
                return;
            }
            ++$position;
        }
    }

    /**
     * @return int position after the closing enclosure run (a delimiter or the end of the record)
     */
    private function endOfQuotedField(string $record, int $position, int $length): int
    {
        while (true) {
            $quote = strpos($record, $this->enclosure, $position);
            if (false === $quote) {
                return $length;
            }
            $end = $quote;
            while ($end < $length && $this->enclosure === $record[$end]) {
                ++$end;
            }
            if ($end >= $length || $this->delimiter === $record[$end]) {
                return $end;
            }
            $position = $end;
        }
    }
}
