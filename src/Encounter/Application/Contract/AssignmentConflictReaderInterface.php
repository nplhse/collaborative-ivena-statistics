<?php

declare(strict_types=1);

namespace App\Encounter\Application\Contract;

use App\Encounter\Application\Assignment\AssignmentConflict;
use App\Encounter\Application\Assignment\AssignmentConflictDetail;
use App\Encounter\Application\Assignment\DeferredAssignment;

/**
 * Open assignment conflicts and deferred records for the conflict page (ADR 037, #1274, #1307).
 */
interface AssignmentConflictReaderInterface
{
    /**
     * Hospitals with at least one open conflict, by name (for administrators, who hold REVIEW everywhere).
     *
     * @return list<array{id: int, name: string}>
     */
    public function hospitalsWithConflicts(): array;

    public function countOf(int $hospitalId): int;

    /**
     * Open conflicts, deferred records and the newest open conflict of each given hospital, for the data pool
     * table of the tool (#1402). Hospitals without any record are missing from the result.
     *
     * @param list<int> $hospitalIds
     *
     * @return array<int, array{open: int, deferred: int, newest_open: ?\DateTimeImmutable}>
     */
    public function poolOf(array $hospitalIds): array;

    /**
     * Newest first.
     *
     * @return list<AssignmentConflict>
     */
    public function conflictsOf(int $hospitalId, int $limit): array;

    /**
     * One open conflict of the hospital with its request and its candidates' core data, for the detail page (#1402);
     * null when it is no longer an open conflict of this hospital.
     */
    public function conflict(int $hospitalId, int $pendingId): ?AssignmentConflictDetail;

    /**
     * The open conflict after the given one in the order of the list (newest first), wrapping around; null when no
     * other conflict is open.
     */
    public function nextOpenAfter(int $hospitalId, int $pendingId): ?int;

    public function countDeferredOf(int $hospitalId): int;

    /**
     * Progress of the hospital's conflicts (#1402). Decided are records with a decision in the decision log
     * (assigned or deferred) that are not open again; the total adds the open conflicts. Conflicts the import
     * resolved by itself have no decision and do not count.
     *
     * @return array{conflicts: int, decided: int}
     */
    public function progressOf(int $hospitalId): array;

    /**
     * Records left unassigned for now, latest decision first.
     *
     * @return list<DeferredAssignment>
     */
    public function deferredOf(int $hospitalId, int $limit): array;
}
