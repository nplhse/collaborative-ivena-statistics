<?php

declare(strict_types=1);

namespace App\Import\Application\Structure;

/**
 * Why a source file has a layout the importer does not understand (#1005), with the facts found.
 */
final readonly class ImportFileStructureProblem
{
    public const string CODE = 'FORMAT_UNSUPPORTED';

    /**
     * @param list<string> $missingHeaders normalized header names
     */
    public function __construct(
        public array $missingHeaders,
        public int $records,
        public int $headerColumns,
        public int $mismatchedRecords,
        /** Record number of the first record with another column count; the header is record 1. */
        public ?int $firstMismatchedRecord,
    ) {
    }

    /**
     * One reject message in the format of the other import errors (`CODE | message | facts`).
     */
    public function message(): string
    {
        $parts = [self::CODE, 'Unsupported file layout'];
        if ([] !== $this->missingHeaders) {
            $parts[] = 'missing columns: '.implode(', ', $this->missingHeaders);
        }
        $parts[] = \sprintf('records: %d', $this->records);
        $parts[] = \sprintf('header columns: %d', $this->headerColumns);
        $parts[] = \sprintf('records with another column count: %d', $this->mismatchedRecords);
        if (null !== $this->firstMismatchedRecord) {
            $parts[] = \sprintf('first at record %d', $this->firstMismatchedRecord);
        }

        return implode(' | ', $parts);
    }
}
