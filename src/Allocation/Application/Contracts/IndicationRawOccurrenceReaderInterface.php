<?php

declare(strict_types=1);

namespace App\Allocation\Application\Contracts;

use App\Allocation\Application\DTO\SampleAllocation;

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
     * @return list<SampleAllocation>
     */
    public function fetchSampleAllocations(int $rawId, ?array $hospitalIds, int $limit = 5): array;
}
