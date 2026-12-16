<?php

declare(strict_types=1);

namespace App\Allocation\Application\Contracts;

use App\Allocation\Domain\Enum\ReferringReviewSegment;
use Doctrine\DBAL\Query\QueryBuilder;

/**
 * Reads of the referring hospital review (ADR 054, section 7). Counts cover the allocations of the given hospitals
 * only; null means all hospitals (administrators). Never reads free text.
 */
interface ReferringReviewReaderInterface
{
    /**
     * @return list<int>
     */
    public function ownedHospitalIds(int $userId): array;

    /**
     * @param list<int> $hospitalIds
     */
    public function hasLinksInHospitals(int $termId, array $hospitalIds): bool;

    /**
     * Rows with `id`, `term`, `decision`, `decided_hospital_name`, `place`, `allocations`, `proposal_hospitals` (distinct
     * resolved hospitals) and `proposal_hospital_name` (the resolved hospital when there is exactly one).
     *
     * @param list<int>|null $hospitalIds
     */
    public function worklist(ReferringReviewSegment $segment, ?string $search, string $sortBy, string $orderBy, ?array $hospitalIds): QueryBuilder;

    /**
     * @param list<int>|null $hospitalIds
     */
    public function nextOpen(?array $hospitalIds, ?string $search, ?int $afterId): ?int;

    /**
     * @param list<int>|null $hospitalIds
     *
     * @return array<string, int> segment value => terms
     */
    public function counts(?array $hospitalIds): array;

    /**
     * @param list<int>|null $hospitalIds
     */
    public function allocations(int $termId, ?array $hospitalIds): int;

    /**
     * How the links are resolved now: allocations per resolved hospital and strategy, unresolved ones with null.
     *
     * @param list<int>|null $hospitalIds
     *
     * @return list<array{hospital_id: int|null, hospital_name: string|null, resolved_by: string|null, allocations: int}>
     */
    public function resolutions(int $termId, ?array $hospitalIds): array;

    /**
     * @param list<int>|null $hospitalIds
     *
     * @return list<array{name: string, allocations: int}>
     */
    public function receivingHospitals(int $termId, ?array $hospitalIds): array;

    /**
     * @param list<int>|null $hospitalIds
     *
     * @return list<array{id: int, public_id: string, created_at: string, hospital_name: string|null}>
     */
    public function sampleAllocations(int $termId, ?array $hospitalIds, int $limit = 5): array;

    /**
     * The address cities of the catalog hospitals, for a place decision.
     *
     * @return list<string>
     */
    public function places(): array;
}
