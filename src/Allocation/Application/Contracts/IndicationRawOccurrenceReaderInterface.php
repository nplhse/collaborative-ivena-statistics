<?php

declare(strict_types=1);

namespace App\Allocation\Application\Contracts;

/**
 * The allocations that contain a raw indication, as primary or secondary indication.
 */
interface IndicationRawOccurrenceReaderInterface
{
    /**
     * Number of allocations of all hospitals.
     */
    public function fetchOccurrenceCount(int $rawId): int;

    /**
     * Newest allocations of the given hospitals; null means all hospitals (administrators, #1566).
     *
     * @param list<int>|null $hospitalIds
     *
     * @return list<array{id: int, public_id: string, created_at: string, hospital_name: string|null}>
     */
    public function fetchSampleAllocations(int $rawId, ?array $hospitalIds, int $limit = 5): array;
}
