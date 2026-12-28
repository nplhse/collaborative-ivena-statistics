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
     * @return list<array{id: int, notes: string, dispatch_area_id: int, hospital_id: int}>
     */
    public function pendingBatch(int $afterId, int $limit, int $version): array;

    /**
     * Replaces the vehicle links, referring term links and pathogens of the given allocations and sets their extractor
     * version, in one transaction.
     *
     * @param array<int, array{pathogens: list<string>, unknown_pathogen: bool}>                                                $allocations    by id
     * @param list<array{allocation_id: int, vehicle_id: int, position: int, written_prefix: string|null}>                      $links
     * @param list<array{allocation_id: int, referring_term_id: int, resolved_hospital_id: int|null, resolved_by: string|null}> $referringLinks
     */
    public function replaceFacts(array $allocations, array $links, int $version, array $referringLinks): void;
}
