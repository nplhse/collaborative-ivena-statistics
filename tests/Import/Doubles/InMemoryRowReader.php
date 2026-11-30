<?php

declare(strict_types=1);

namespace App\Tests\Import\Doubles;

use App\Import\Application\Contracts\RowReaderInterface;

/**
 * Reads rows from memory the way SplCsvRowReader reads them from a file; RowReaderContract holds both to the same
 * expectations. Unlike a file, it can be built without a header.
 */
final readonly class InMemoryRowReader implements RowReaderInterface
{
    /** @var list<string>|null */
    private ?array $headerRow;

    /**
     * @param list<string>|null  $rawHeaderRow
     * @param list<list<string>> $numericRows
     */
    public function __construct(?array $rawHeaderRow = null, private array $numericRows = [])
    {
        $this->headerRow = null === $rawHeaderRow ? null : $this->makeUniqueHeaders(\array_map($this->normalizeHeader(...), $rawHeaderRow));
    }

    /**
     * @param array<int,array<string,string>> $assocRows
     */
    public static function fromAssocRows(array $assocRows): self
    {
        if ([] === $assocRows) {
            return new self([], []);
        }

        $header = \array_keys($assocRows[0]);
        $numeric = [];

        foreach ($assocRows as $row) {
            $values = [];
            foreach ($header as $h) {
                $values[] = $row[$h] ?? '';
            }
            $numeric[] = $values;
        }

        return new self($header, $numeric);
    }

    #[\Override]
    /** @return list<string>|null */
    public function header(): ?array
    {
        return $this->headerRow;
    }

    #[\Override]
    /** @return iterable<list<string>> */
    public function rows(): iterable
    {
        foreach ($this->numericRows as $row) {
            $trimmed = \array_map(\trim(...), $row);
            if (array_all($trimmed, static fn (string $cell): bool => '' === $cell)) {
                continue;
            }

            yield $trimmed;
        }
    }

    #[\Override]
    /** @return iterable<array<string,string>> */
    public function rowsAssoc(): iterable
    {
        if (null === $this->headerRow) {
            throw new \RuntimeException('rowsAssoc() requires a header.');
        }

        $count = \count($this->headerRow);
        foreach ($this->rows() as $row) {
            $values = \array_pad(\array_slice($row, 0, $count), $count, '');

            yield \array_combine($this->headerRow, $values);
        }
    }

    private function normalizeHeader(string $header): string
    {
        $header = \Normalizer::normalize(\trim($header), \Normalizer::FORM_C);
        $header = false === $header ? '' : $header;
        $map = ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'Ä' => 'ae', 'Ö' => 'oe', 'Ü' => 'ue', 'ß' => 'ss'];
        $header = \strtr($header, $map);
        $header = \preg_replace('/[^A-Za-z0-9]+/', ' ', $header) ?? '';
        $header = \trim(\preg_replace('/\s+/', ' ', $header) ?? '');

        if ('' === $header) {
            return '';
        }

        return \implode('_', \explode(' ', \strtolower($header)));
    }

    /**
     * @param list<string> $headers
     *
     * @return list<string>
     */
    private function makeUniqueHeaders(array $headers): array
    {
        $result = [];
        $seen = [];
        foreach ($headers as $index => $header) {
            $name = '' !== $header ? $header : 'col_'.($index + 1);
            $seen[$name] = ($seen[$name] ?? 0) + 1;
            $result[] = 1 === $seen[$name] ? $name : $name.'_'.$seen[$name];
        }

        return $result;
    }
}
