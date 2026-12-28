<?php

declare(strict_types=1);

namespace App\Allocation\Application\Contracts;

/**
 * Reads and writes the rows of the normalized indication backfill: raw.normalized follows raw.target, allocations and
 * their projection rows follow raw.normalized (ADR 009). In a dry run the methods only count.
 */
interface IndicationNormalizedBackfillStoreInterface
{
    /**
     * @return list<int> ascending
     */
    public function importIdsWithAllocations(): array;

    public function syncRawNormalizedFromTargetForRawId(int $indicationRawId): void;

    public function updateAllocationPrimaryForRawId(int $indicationRawId): int;

    public function updateAllocationSecondaryForRawId(int $indicationRawId): int;

    public function updateMciCasesForRawId(int $indicationRawId): int;

    public function updateProjectionForRawId(int $indicationRawId): int;

    public function countOrUpdateRawNormalizedFromTarget(bool $dryRun): int;

    public function countOrUpdateAllocationPrimary(bool $dryRun): int;

    public function countOrUpdateAllocationSecondary(bool $dryRun): int;
}
