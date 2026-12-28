<?php

declare(strict_types=1);

namespace App\Encounter\Contract\Plugin;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Removes what an encounter plugin stores about one hospital beyond its imports, when the hospital's data is removed
 * (#1539, ADR 052 section 9). Its imports are already gone when removeForHospital() is called (their import data
 * removers ran); the encounters of the hospital are removed after it. clearAuditChangesForHospital() is called first,
 * before any import of the hospital is deleted.
 *
 * Every plugin bundle provides one (`app:plugin:status --strict` checks it, #2893); a plugin without hospital data
 * returns an empty array. Running it again for the same hospital changes nothing more.
 */
#[AutoconfigureTag(self::TAG)]
interface EncounterHospitalDataRemoverInterface
{
    public const string TAG = 'encounter.hospital_data_remover';

    /** Short snake_case name, used as the prefix of the items in the removal report. */
    public function key(): string;

    /**
     * @return array<string, int> rows the removal will take per item, for the preview
     */
    public function countForHospital(int $hospitalId): array;

    /**
     * Empties the audit `changes` of the plugin's audited entities of the hospital that the removal deletes (ADR 052,
     * section 9), with `AuditPersonalValueEraser`. Called before the hospital's imports are deleted, because deleting
     * them (and its allocations) already takes some of these rows. A plugin without audited entities does nothing.
     */
    public function clearAuditChangesForHospital(int $hospitalId): void;

    /**
     * @return array<string, int> rows removed per item
     */
    public function removeForHospital(int $hospitalId): array;
}
