<?php

declare(strict_types=1);

namespace App\Allocation\Application\Contracts;

use App\Allocation\Application\FreeText\Extraction\VehicleKey;

/**
 * Finds or creates the row of a vehicle spelling (ADR 054). Import and backfill share it, so a spelling gets exactly
 * one row, also when several runs meet it at the same time.
 */
interface VehicleRegistryInterface
{
    /** Forgets the ids remembered by an earlier run; call it at the start of every run. */
    public function reset(): void;

    /** The id of the spelling's row; creates the row with the key's starting values when it is missing. */
    public function idFor(VehicleKey $key): int;

    /** Rows this instance created since the last reset. */
    public function createdCount(): int;
}
