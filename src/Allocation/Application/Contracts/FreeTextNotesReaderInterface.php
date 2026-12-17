<?php

declare(strict_types=1);

namespace App\Allocation\Application\Contracts;

/**
 * Reads the filled free texts of all allocations for the extraction (ADR 054). The texts never leave the extraction.
 */
interface FreeTextNotesReaderInterface
{
    /**
     * Filled notes (not NULL, not only whitespace) in the order of the allocation id.
     *
     * @return iterable<string>
     */
    public function filledNotes(): iterable;
}
