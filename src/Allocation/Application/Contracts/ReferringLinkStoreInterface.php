<?php

declare(strict_types=1);

namespace App\Allocation\Application\Contracts;

/**
 * Reads and updates the stored resolution of the referring term links (ADR 054, section 7), for resolving them again
 * after changes to the catalog.
 */
interface ReferringLinkStoreInterface
{
    /**
     * Links with their term, the term's decision and the receiving hospital, in id order; only those of one term when
     * given.
     *
     * @return list<array{id: int, term_id: int, term: string, decision: string|null, decided_hospital_id: int|null, place: string|null, receiving_hospital_id: int, resolved_hospital_id: int|null, resolved_by: string|null}>
     */
    public function linkBatch(int $afterId, int $limit, ?int $termId = null): array;

    /**
     * @param list<array{id: int, resolved_hospital_id: int|null, resolved_by: string|null}> $resolutions
     */
    public function updateResolutions(array $resolutions): void;

    /** Deletes the links of a rejected term. */
    public function deleteLinksOfTerm(int $termId): void;
}
