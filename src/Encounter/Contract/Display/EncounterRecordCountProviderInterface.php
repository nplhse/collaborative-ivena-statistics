<?php

declare(strict_types=1);

namespace App\Encounter\Contract\Display;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * How many records a schema holds for each encounter (ADR 037, #2698), for the encounter list of the back office.
 * The core asks once per page with the encounter ids of that page; keep it to one query per call.
 */
#[AutoconfigureTag(self::TAG)]
interface EncounterRecordCountProviderInterface
{
    public const string TAG = 'encounter.record_count';

    /**
     * The schema whose records are counted; its dimension gives the label.
     */
    public function schema(): string;

    /**
     * @param list<int> $encounterIds
     *
     * @return array<int, int> number of records by encounter id; none for an encounter without records
     */
    public function recordCounts(array $encounterIds): array;
}
