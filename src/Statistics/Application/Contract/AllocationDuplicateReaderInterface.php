<?php

declare(strict_types=1);

namespace App\Statistics\Application\Contract;

use App\Statistics\Application\Projection\DeduplicationStrategy;

/**
 * Finds duplicate allocations for AllocationProjectionDeduplicator. Within a group of duplicates the keeper is the row
 * of the newest import, then the most complete row, then the lowest id; every other row of the group is a duplicate.
 * A null hospital id means all hospitals.
 */
interface AllocationDuplicateReaderInterface
{
    public function countDuplicateRows(DeduplicationStrategy $strategy, ?int $hospitalId): int;

    public function countDuplicateGroups(DeduplicationStrategy $strategy, ?int $hospitalId): int;

    /**
     * @return list<int> the lowest duplicate allocation ids, ascending
     */
    public function sampleDuplicateIds(DeduplicationStrategy $strategy, ?int $hospitalId, int $limit): array;

    /**
     * @return list<int> the duplicate allocation ids of both strategies, ascending
     */
    public function duplicateAllocationIds(?int $hospitalId): array;

    /**
     * @param non-empty-list<int> $allocationIds
     */
    public function countAllocationsOfImport(array $allocationIds, int $importId): int;

    /**
     * Groups of hospital and ENR hash whose allocations span more than one calendar year (informational only).
     */
    public function countEnrHashGroupsSpanningMultipleYears(?int $hospitalId): int;

    /**
     * Projection rows whose allocation no longer exists.
     */
    public function countOrphanProjections(): int;

    /**
     * @param list<int> $allocationIds
     *
     * @return list<int> the distinct assessment ids of these allocations
     */
    public function assessmentIdsOfAllocations(array $allocationIds): array;
}
