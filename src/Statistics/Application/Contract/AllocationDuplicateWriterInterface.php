<?php

declare(strict_types=1);

namespace App\Statistics\Application\Contract;

/**
 * Deletes duplicate allocations and the rows that belong to them for AllocationProjectionDeduplicator.
 */
interface AllocationDuplicateWriterInterface
{
    /**
     * Runs the operation in one transaction: commits when it returns, rolls back and rethrows when it throws.
     *
     * @template T
     *
     * @param \Closure(): T $operation
     *
     * @return T
     */
    public function transactional(\Closure $operation): mixed;

    /**
     * @param list<int> $allocationIds
     */
    public function deleteProjectionRows(array $allocationIds): int;

    /**
     * @param list<int> $allocationIds
     */
    public function deleteAllocations(array $allocationIds): int;

    /**
     * @param list<int> $assessmentIds
     */
    public function deleteAssessments(array $assessmentIds): int;

    /**
     * Deletes the projection rows whose allocation no longer exists.
     */
    public function deleteOrphanProjections(): int;
}
