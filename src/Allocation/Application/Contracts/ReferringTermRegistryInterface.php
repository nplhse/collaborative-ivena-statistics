<?php

declare(strict_types=1);

namespace App\Allocation\Application\Contracts;

use App\Allocation\Application\FreeText\Referring\ReferringTermState;

/**
 * Finds or creates the row of a referring hospital term (ADR 054, section 7). Import and backfill share it, so a term
 * gets exactly one row, also when several runs meet it at the same time.
 */
interface ReferringTermRegistryInterface
{
    /** Forgets the terms remembered by an earlier run; call it at the start of every run. */
    public function reset(): void;

    /** The term with the decision of the review; creates an open row when it is missing. */
    public function stateFor(string $term): ReferringTermState;

    /** Rows this instance created since the last reset. */
    public function createdCount(): int;
}
