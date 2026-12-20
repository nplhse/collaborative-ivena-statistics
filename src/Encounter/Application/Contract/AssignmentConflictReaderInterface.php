<?php

declare(strict_types=1);

namespace App\Encounter\Application\Contract;

use App\Encounter\Application\Assignment\AssignmentConflict;
use App\Encounter\Application\Assignment\AssignmentConflictDetail;
use App\Encounter\Application\Assignment\DeferredAssignment;

/**
 * Open assignment conflicts and deferred records for the conflict page (ADR 037, #1274, #1307).
 *
 * `$schemas` limits a method to the records of these schemas, the ones whose plugin the viewer holds REVIEW for
 * (AssignmentReviewScope, #2900); null means every schema.
 */
interface AssignmentConflictReaderInterface
{
    /**
     * Hospitals with at least one open conflict, by name (for administrators, who hold REVIEW everywhere).
     *
     * @return list<array{id: int, name: string}>
     */
    public function hospitalsWithConflicts(): array;

    /**
     * @param list<string>|null $schemas
     */
    public function countOf(int $hospitalId, ?array $schemas = null): int;

    /**
     * Open conflicts, deferred records and the newest open conflict of each given hospital, for the data pool
     * table of the tool (#1402). Hospitals without any record are missing from the result.
     *
     * @param list<int>         $hospitalIds
     * @param list<string>|null $schemas
     *
     * @return array<int, array{open: int, deferred: int, newest_open: ?\DateTimeImmutable}>
     */
    public function poolOf(array $hospitalIds, ?array $schemas = null): array;

    /**
     * Newest first.
     *
     * @param list<string>|null $schemas
     *
     * @return list<AssignmentConflict>
     */
    public function conflictsOf(int $hospitalId, int $limit, ?array $schemas = null): array;

    /**
     * One open conflict of the hospital with its request and its candidates' core data, for the detail page (#1402);
     * null when it is no longer an open conflict of this hospital or not one of the given schemas.
     *
     * @param list<string>|null $schemas
     */
    public function conflict(int $hospitalId, int $pendingId, ?array $schemas = null): ?AssignmentConflictDetail;

    /**
     * The open conflict after the given one in the order of the list (newest first), wrapping around; null when no
     * other conflict is open.
     *
     * @param list<string>|null $schemas
     */
    public function nextOpenAfter(int $hospitalId, int $pendingId, ?array $schemas = null): ?int;

    /**
     * @param list<string>|null $schemas
     */
    public function countDeferredOf(int $hospitalId, ?array $schemas = null): int;

    /**
     * Progress of the hospital's conflicts (#1402). Decided are records with a decision in the decision log
     * (assigned or deferred) that are not open again; the total adds the open conflicts. Conflicts the import
     * resolved by itself have no decision and do not count.
     *
     * @param list<string>|null $schemas
     *
     * @return array{conflicts: int, decided: int}
     */
    public function progressOf(int $hospitalId, ?array $schemas = null): array;

    /**
     * Records left unassigned for now, latest decision first.
     *
     * @param list<string>|null $schemas
     *
     * @return list<DeferredAssignment>
     */
    public function deferredOf(int $hospitalId, int $limit, ?array $schemas = null): array;
}
