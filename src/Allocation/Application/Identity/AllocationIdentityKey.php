<?php

declare(strict_types=1);

namespace App\Allocation\Application\Identity;

/**
 * Identity of an IVENA allocation across imports and runs, independent of its surrogate id: hospital,
 * `case_id_hash` (may be null) and the event fingerprint below.
 *
 * Used by the deduplication of allocations (`AllocationProjectionDeduplicator`) and as the carry-over key of
 * match decisions when an allocation import is reprocessed (ADR 050). Both must use the same key, so it lives
 * here once. Changing the fingerprint changes which rows count as duplicates and which decisions survive a
 * reprocess.
 */
final class AllocationIdentityKey
{
    /**
     * SQL expression (md5 hex) of the case event of the allocation with table alias $alias: hospital,
     * `created_at`, `arrival_at`, age, gender, urgency, speciality, department, assignment, dispatch area and
     * raw indication.
     */
    public static function eventFingerprintSql(string $alias): string
    {
        if (1 !== preg_match('/^[a-z_][a-z0-9_]*$/', $alias)) {
            throw new \InvalidArgumentException(sprintf('Invalid table alias "%s".', $alias));
        }

        return <<<SQL
md5(concat_ws(
    '|',
    {$alias}.hospital_id::text,
    {$alias}.created_at::text,
    {$alias}.arrival_at::text,
    {$alias}.age::text,
    {$alias}.gender::text,
    {$alias}.urgency::text,
    {$alias}.speciality_id::text,
    {$alias}.department_id::text,
    {$alias}.assignment_id::text,
    {$alias}.dispatch_area_id::text,
    {$alias}.indication_raw_id::text
))
SQL;
    }
}
