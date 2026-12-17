<?php

declare(strict_types=1);

namespace App\Encounter\Application\Contract;

/**
 * Encounters that no clinical record references (ADR 037), for the filter of the encounter list in the back office
 * (#2698). They are few: the daily cleanup removes them.
 */
interface EncountersWithoutRecordsReaderInterface
{
    /**
     * @param list<int>|null $among only these encounters; null for all
     *
     * @return list<int>
     */
    public function encounterIds(?array $among = null): array;
}
