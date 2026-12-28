<?php

declare(strict_types=1);

namespace App\Import\Infrastructure\Adapter;

use App\Import\Application\Contracts\CsvRecordObserverInterface;
use App\Import\Application\Contracts\RowReaderInterface;
use App\Import\Application\Structure\TornClosureRecord;
use App\Import\Infrastructure\Charset\EncodingDetector;

/**
 * SplCsvRowReader.
 *
 * A streaming CSV reader built on top of PHP's SplFileObject with the following features:
 *
 *  - Streams rows without loading the entire file into memory
 *  - Converts input encoding (ISO-8859-1 or CP850) to UTF-8
 *  - Automatically normalizes header names into snake_case, replacing German umlauts and ß
 *    with ASCII equivalents (ä→ae, ö→oe, ü→ue, ß→ss)
 *  - Provides both raw rows (numeric arrays) and associative rows with normalized headers
 *  - Skips empty lines and trims values
 *  - Joins closure records that a multi-line remark tore apart ({@see TornClosureRecord})
 *
 * Example:
 *   CSV Header: "Ärztlich Begleitet"
 *   Normalized: "aerztlich_begleitet"
 *
 * Use rows() to iterate over raw numeric rows,
 * or rowsAssoc() to iterate over associative rows keyed by normalized headers.
 *
 * This allows robust and predictable mapping from CSV files to DTOs and Entities,
 * independent of the original header formatting or character set.
 */
final class SplCsvRowReader implements RowReaderInterface
{
    /** @var array<int,string>|null */
    private ?array $headerRow = null;

    private readonly \SplFileObject $file;
    private readonly string $delimiter;
    private readonly string $enclosure;
    private readonly string $escape;
    private readonly IvenaQuotedCsvParser $csvParser;
    private ?int $expectedColumnCount = null;
    private readonly ?TornClosureRecord $tornRecord;

    /**
     * Physical lines read ahead for a quoted field that never closed, the next line last. They
     * are read again as records of their own.
     *
     * @var list<string>
     */
    private array $pendingLines = [];

    /** Raw text of the record read last, with its line breaks (for the observer). */
    private string $lastRaw = '';

    /** Physical lines of the record read last. */
    private int $lastPhysicalLines = 0;

    /** Whether the file ends its lines with CR only and is read with CR converted to LF (#2338). */
    private readonly bool $crLineEndings;

    /**
     * Upper bound for one record that spans several physical lines. IVENA closure exports
     * list up to a few hundred departments in one cell (a few KB); a quote that never
     * closes must not swallow the rest of the file.
     */
    private const int MAX_RECORD_BYTES = 65536;

    /**
     * How often a record whose quotes are not balanced yet is parsed to see whether it is complete anyway (an
     * unescaped inner quote). Each attempt parses the whole record, so the number of attempts is limited.
     */
    private const int MAX_UNBALANCED_PARSES = 20;

    public function __construct(
        \SplFileObject $file,
        EncodingDetector $detector,
        SplCsvStreamFactory $streamFactory,
        string $encodingHint = 'auto',
        string $delimiter = ';',
        string $enclosure = '"',
        string $escape = '',
        ?IvenaQuotedCsvParser $csvParser = null,
        private readonly ?CsvRecordObserverInterface $observer = null,
    ) {
        $path = $file->getRealPath();
        if (false === $path) {
            throw new \RuntimeException('Cannot resolve CSV path.');
        }

        $sourceEncoding = $detector->detectFromPath($path, $encodingHint);
        $this->crLineEndings = $streamFactory->usesCrLineEndings($path);

        $this->file = $streamFactory->openUtf8($path, $sourceEncoding, $delimiter, $enclosure, $escape, readCsv: false);
        $this->delimiter = $delimiter;
        $this->enclosure = $enclosure;
        $this->escape = $escape;
        $this->csvParser = $csvParser ?? new IvenaQuotedCsvParser();
        $this->observer?->fileOpened($sourceEncoding, "\xEF\xBB\xBF" === @file_get_contents($path, false, null, 0, 3));

        $rawHeaderRow = $this->readUtf8Row();
        if (null === $rawHeaderRow) {
            throw new \RuntimeException('CSV appears to be empty or header row could not be read.');
        }

        $normalized = \array_map($this->normalizeHeader(...), $rawHeaderRow);
        $this->headerRow = $this->makeUniqueHeaders($normalized);
        $this->expectedColumnCount = \count($this->headerRow);
        $this->tornRecord = TornClosureRecord::forHeader($this->headerRow);
    }

    #[\Override]
    public function header(): ?array
    {
        return $this->headerRow;
    }

    #[\Override]
    public function rows(): iterable
    {
        /** @var list<array{cells: list<string>, raw: string, lines: int}> $group a record and the pieces after it */
        $group = [];
        foreach ($this->records() as $record) {
            $isPiece = $this->tornRecord instanceof TornClosureRecord && TornClosureRecord::isPiece($record['cells']);
            if ([] !== $group && (!$isPiece || \count($group) > TornClosureRecord::MAX_PIECES)) {
                foreach ($this->joinTornRecord($group) as $cells) {
                    yield $cells;
                }
                $group = [];
            }
            $group[] = $record;
        }

        foreach ($this->joinTornRecord($group) as $cells) {
            yield $cells;
        }
    }

    /**
     * @param list<array{cells: list<string>, raw: string, lines: int}> $group
     *
     * @return iterable<list<string>> one record when the group is a torn record, otherwise the group as it is
     */
    private function joinTornRecord(array $group): iterable
    {
        $joined = \count($group) > 1 ? $this->tornRecord?->join(array_column($group, 'cells')) : null;
        if (null !== $joined) {
            $this->observer?->recordRead(implode('', array_column($group, 'raw')), array_sum(array_column($group, 'lines')));
            $this->observer?->recordRepaired();

            yield $joined;

            return;
        }

        foreach ($group as $record) {
            $this->observer?->recordRead($record['raw'], $record['lines']);

            yield $record['cells'];
        }
    }

    /**
     * @return iterable<array{cells: list<string>, raw: string, lines: int}>
     */
    private function records(): iterable
    {
        while (false !== ($row = $this->readCsvRow())) {
            if ($row === [null]) {
                continue;
            }

            $utf8 = [];
            foreach ($row as $i => $value) {
                $cell = $value ?? '';
                if (0 === $i) {
                    $cell = $this->stripBom($cell);
                }
                $cell = $this->nfc($this->normalizeLineBreaks($cell));
                $utf8[] = \trim($cell);
            }
            $allEmpty = array_all($utf8, fn (string $cell): bool => '' === $cell);
            if ($allEmpty) {
                continue;
            }

            yield ['cells' => $utf8, 'raw' => $this->observedRaw(), 'lines' => $this->lastPhysicalLines];
        }
    }

    #[\Override]
    public function rowsAssoc(): iterable
    {
        if (null === $this->headerRow) {
            throw new \RuntimeException('CSV header is missing or invalid.');
        }

        $len = \count($this->headerRow);
        foreach ($this->rows() as $row) {
            $cnt = \count($row);
            if ($cnt > $len) {
                $row = \array_slice($row, 0, $len);
            } elseif ($cnt < $len) {
                $row = \array_pad($row, $len, '');
            }
            yield \array_combine($this->headerRow, $row);
        }
    }

    /** @return array<int,string>|null */
    private function readUtf8Row(): ?array
    {
        $row = $this->readCsvRow();
        if (false === $row || $row === [null]) {
            return null;
        }

        $this->observer?->headerRead($this->observedRaw());

        $out = [];
        foreach ($row as $i => $value) {
            $cell = $value ?? '';
            if (0 === $i) {
                $cell = $this->stripBom($cell);
            }
            $cell = $this->nfc($this->normalizeLineBreaks($cell));
            $out[] = \trim($cell);
        }

        return $out;
    }

    /**
     * Read one CSV record. A quoted field may continue on the next physical lines; its
     * line breaks stay part of the field. A line that already has the expected column
     * count is left intact, so an unescaped inner quote does not swallow the following row.
     * A quote that does not close before the end of the file or MAX_RECORD_BYTES keeps
     * only the first line; the lines read ahead are read again as records of their own.
     * Only a line with a quote can end the record, so the record is not parsed after other lines.
     *
     * @return array<int,string|null>|false
     */
    private function readCsvRow(): array|false
    {
        $first = $this->nextLine();
        if (null === $first) {
            return false;
        }

        $line = $first;
        $parsed = $this->parseRecord($line);
        $readAhead = [];
        $unbalancedParses = 0;
        while ($this->quotedFieldContinues($line, $parsed)) {
            do {
                $next = \strlen($line) <= self::MAX_RECORD_BYTES ? $this->nextLine() : null;
                if (null === $next) {
                    $this->pendingLines = [...$this->pendingLines, ...\array_reverse($readAhead)];
                    $this->lastRaw = $first;
                    $this->lastPhysicalLines = 1;

                    return $this->parseRecord($first);
                }

                $readAhead[] = $next;
                $line .= $next;
                $quotes = substr_count($next, $this->enclosure);
                $balanced = 1 === $quotes % 2;
            } while (!$balanced && (0 === $quotes || ++$unbalancedParses > self::MAX_UNBALANCED_PARSES));

            $parsed = $this->parseRecord($line);
        }

        $this->lastRaw = $line;
        $this->lastPhysicalLines = 1 + \count($readAhead);

        return $parsed;
    }

    private function nextLine(): ?string
    {
        if ([] !== $this->pendingLines) {
            return \array_pop($this->pendingLines);
        }

        if ($this->file->eof()) {
            return null;
        }

        return $this->file->fgets();
    }

    /**
     * The record read last as the observer should see it: in a CR file the line breaks the stream filter turned into
     * LF are CRs again, so the format profile reports the file's own line endings (#1993, #2338).
     */
    private function observedRaw(): string
    {
        return $this->crLineEndings ? (string) preg_replace('/(?<!\r)\n/', "\r", $this->lastRaw) : $this->lastRaw;
    }

    private function normalizeLineBreaks(string $value): string
    {
        return \str_replace(["\r\n", "\r"], "\n", $value);
    }

    /**
     * @return array<int, string|null>
     */
    private function parseRecord(string $line): array
    {
        return $this->csvParser->parseLine(
            $line,
            $this->delimiter,
            $this->enclosure,
            $this->escape,
            $this->expectedColumnCount,
        );
    }

    /**
     * @param array<int, string|null> $parsed
     */
    private function quotedFieldContinues(string $line, array $parsed): bool
    {
        if (null === $this->expectedColumnCount || \count($parsed) === $this->expectedColumnCount || '' === $this->enclosure) {
            return false;
        }

        return 1 === substr_count($line, $this->enclosure) % 2;
    }

    private function nfc(string $value): string
    {
        if (\function_exists('normalizer_normalize')) {
            $formC = \defined('\Normalizer::FORM_C') ? \Normalizer::FORM_C : 4;
            $n = \normalizer_normalize($value, $formC);

            return false !== $n ? $n : $value;
        }

        if (\class_exists(\Normalizer::class)) {
            $n = \Normalizer::normalize($value, \Normalizer::FORM_C);

            return false !== $n ? $n : $value;
        }

        return $value;
    }

    private function stripBom(string $value): string
    {
        return \str_starts_with($value, "\xEF\xBB\xBF") ? \substr($value, 3) : $value;
    }

    private function normalizeHeader(string $header): string
    {
        $header = $this->nfc(\trim($header));

        $map = [
            'ä' => 'ae', 'Ä' => 'ae', 'ö' => 'oe', 'Ö' => 'oe', 'ü' => 'ue', 'Ü' => 'ue', 'ß' => 'ss',
        ];
        $header = \strtr($header, $map);
        $header = \preg_replace('/[^A-Za-z0-9]+/', ' ', $header) ?? '';
        $header = \trim(\preg_replace('/\s+/', ' ', $header) ?? '');

        return '' === $header ? '' : \implode('_', \explode(' ', \strtolower($header)));
    }

    /**
     * @param array<int, string> $headers
     *
     * @return list<string>
     */
    private function makeUniqueHeaders(array $headers): array
    {
        $result = [];
        $seen = [];
        foreach ($headers as $idx => $h) {
            $name = '' !== $h ? $h : 'col_'.($idx + 1);
            if (!isset($seen[$name])) {
                $seen[$name] = 1;
                $result[] = $name;
            } else {
                ++$seen[$name];
                $result[] = $name.'_'.$seen[$name]; // ab _2
            }
        }

        return $result;
    }
}
