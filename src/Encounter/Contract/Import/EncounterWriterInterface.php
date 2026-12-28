<?php

declare(strict_types=1);

namespace App\Encounter\Contract\Import;

use App\Encounter\Contract\Assignment\EncounterBaseData;

/**
 * Creates and changes the encounters of a schema's records (#2885). Plugins write the core table `encounter` only
 * through this service. It uses the application's database connection, so it runs inside the caller's transaction
 * and savepoints.
 */
interface EncounterWriterInterface
{
    /**
     * Creates an encounter from $base and returns its id.
     */
    public function create(EncounterBaseData $base): int;

    /**
     * Gives an encounter the base data of a reprocessed file: case key, anchor, age and gender. Hospital and key
     * generation in $base must be those of the encounter. Its id, creation time and IVENA assignment stay.
     */
    public function update(int $encounterId, EncounterBaseData $base): void;
}
