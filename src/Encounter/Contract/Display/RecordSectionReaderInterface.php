<?php

declare(strict_types=1);

namespace App\Encounter\Contract\Display;

/**
 * The record sections of every schema for one encounter that the current user may see (ADR 037, ADR 059, #2900): the
 * sections of a plugin only with VIEW_CASES on the hospital for that plugin. For pages of a plugin that show the
 * records of other plugins too, such as a detail page of one record. The caller checks its own access to the encounter.
 */
interface RecordSectionReaderInterface
{
    /**
     * @return list<RecordSection> none for an unknown hospital
     */
    public function visibleSections(int $encounterId, int $hospitalId): array;
}
