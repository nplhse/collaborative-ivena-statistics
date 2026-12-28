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

    /**
     * Deletes the open terms that no allocation links to any more, because a term can contain a person's name (#3279).
     * Decided terms stay, so that a rejected term is not proposed again. Terms younger than one day stay as well: a
     * running backfill creates a term before it writes the link (#3486).
     *
     * @return int number of deleted terms
     */
    public function deleteUnusedOpenTerms(): int;

    /** Rows this instance created since the last reset. */
    public function createdCount(): int;
}
