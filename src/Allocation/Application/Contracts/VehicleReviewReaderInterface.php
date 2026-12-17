<?php

declare(strict_types=1);

namespace App\Allocation\Application\Contracts;

use App\Allocation\Domain\Enum\VehicleReviewSegment;
use Doctrine\DBAL\Query\QueryBuilder;

/**
 * Reads of the vehicle review (ADR 054). Counts cover the allocations of the given hospitals only; null means all
 * hospitals (administrators). Never reads free text.
 */
interface VehicleReviewReaderInterface
{
    /**
     * @return list<int>
     */
    public function ownedHospitalIds(int $userId): array;

    /**
     * @param list<int> $hospitalIds
     */
    public function hasLinksInHospitals(int $vehicleId, array $hospitalIds): bool;

    /**
     * Rows of the worklist with `id`, `region_code`, `call_sign`, `type`, `status`, `dispatch_area_name`,
     * `dispatch_area_basis` and `occurrences`.
     *
     * @param list<int>|null $hospitalIds
     */
    public function worklist(
        VehicleReviewSegment $segment,
        ?string $search,
        string $sortBy,
        string $orderBy,
        ?array $hospitalIds,
    ): QueryBuilder;

    /**
     * Next open spelling after the given one, in the order of the worklist (most occurrences first). Without a current
     * spelling, the first open one.
     *
     * @param list<int>|null $hospitalIds
     */
    public function nextOpen(?array $hospitalIds, ?string $search, ?int $afterId): ?int;

    /**
     * Spellings per status, for the tabs and the progress.
     *
     * @param list<int>|null $hospitalIds
     *
     * @return array<string, int> status value => spellings
     */
    public function countsByStatus(?array $hospitalIds): array;

    /**
     * @param list<int>|null $hospitalIds
     */
    public function occurrences(int $vehicleId, ?array $hospitalIds): int;

    /**
     * How the spelling was written: occurrences per written prefix value, the key '' for "no prefix".
     *
     * @param list<int>|null $hospitalIds
     *
     * @return array<string, int>
     */
    public function prefixCounts(int $vehicleId, ?array $hospitalIds): array;

    /**
     * Dispatch areas of the allocations that name the spelling.
     *
     * @param list<int>|null $hospitalIds
     *
     * @return list<array{id: int, name: string, occurrences: int}>
     */
    public function allocationDispatchAreas(int $vehicleId, ?array $hospitalIds): array;

    /**
     * Dispatch areas of the confirmed spellings with the same regional code, with the number of spellings each.
     * More than one entry means the code points to two dispatch areas.
     *
     * @return list<array{id: int, name: string, vehicles: int}>
     */
    public function confirmedDispatchAreasOfCode(string $regionCode): array;

    /**
     * Ids of the open spellings with the code that have no dispatch area yet, which the bulk option of the review fills.
     * With hospitals, only spellings that occur in their allocations.
     *
     * @param list<int>|null $hospitalIds
     *
     * @return list<int>
     */
    public function openWithoutDispatchAreaOfCode(string $regionCode, ?array $hospitalIds): array;

    /**
     * Aliases of a canonical spelling with their own occurrences, for administrators.
     *
     * @return list<array{id: int, label: string, occurrences: int}>
     */
    public function aliasesOf(int $vehicleId): array;

    /**
     * Canonical spellings with the same call sign that may be the same vehicle: another or no regional code, and the
     * same dispatch area or none.
     *
     * @return list<array{id: int, label: string, status: string, occurrences: int}>
     */
    public function mergeCandidates(int $vehicleId): array;

    /**
     * Ids of the spellings with exactly this regional code (null: none) and call sign.
     *
     * @return list<int>
     */
    public function findSpellings(?string $regionCode, string $callSign): array;

    /**
     * Newest allocations that name the spelling, for links to Explore.
     *
     * @param list<int>|null $hospitalIds
     *
     * @return list<array{id: int, public_id: string, created_at: string, hospital_name: string|null}>
     */
    public function sampleAllocations(int $vehicleId, ?array $hospitalIds, int $limit = 5): array;
}
