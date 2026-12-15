<?php

declare(strict_types=1);

namespace App\Allocation\Application\Contracts;

/**
 * Reads and writes the allocations of the free-text backfill (ADR 054).
 */
interface FreeTextBackfillStoreInterface
{
    /**
     * Allocations with a filled free text that were never extracted or with an older extractor version, in id order.
     *
     * @return list<array{id: int, notes: string, dispatch_area_id: int}>
     */
    public function pendingBatch(int $afterId, int $limit, int $version): array;

    /**
     * Replaces the vehicle links of the given allocations and sets their extractor version, in one transaction.
     *
     * @param list<int>                                                                                    $allocationIds
     * @param list<array{allocation_id: int, vehicle_id: int, position: int, written_prefix: string|null}> $links
     */
    public function replaceLinks(array $allocationIds, array $links, int $version): void;
}
