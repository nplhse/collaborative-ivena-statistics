<?php

declare(strict_types=1);

namespace App\Encounter\Infrastructure\Query;

use App\Encounter\Application\Assignment\AssignmentCandidateDetail;
use App\Encounter\Application\Assignment\AssignmentConflict;
use App\Encounter\Application\Assignment\AssignmentConflictCandidate;
use App\Encounter\Application\Assignment\AssignmentConflictDetail;
use App\Encounter\Application\Assignment\ConflictAllocation;
use App\Encounter\Application\Assignment\DeferredAssignment;
use App\Encounter\Application\Contract\AssignmentConflictReaderInterface;
use App\Encounter\Application\Display\EncounterLinkRegistry;
use App\Encounter\Contract\Assignment\AssignmentKind;
use App\Encounter\Contract\Assignment\CandidateReason;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/**
 * Open assignment conflicts (`encounter_pending_assignment` with status `open` and kind ambiguous or
 * contradictory) and deferred records (#1307) of a hospital, with the anchor and the record page link of each
 * candidate (from the encounter schemas, #1300).
 */
final readonly class AssignmentConflictQuery implements AssignmentConflictReaderInterface
{
    private const array CONFLICT_KINDS = ['ambiguous', 'contradictory'];

    /** Only the schemas the viewer may review (#2900); every schema with `every_schema`. */
    private const string SCHEMA_FILTER = '(:every_schema OR exchange_schema IN (:schemas))';

    private const array SCHEMA_TYPES = ['every_schema' => ParameterType::BOOLEAN, 'schemas' => ArrayParameterType::STRING];

    public function __construct(
        private Connection $connection,
        private EncounterLinkRegistry $links,
    ) {
    }

    #[\Override]
    public function hospitalsWithConflicts(): array
    {
        /** @var list<array{id: int|string, name: string}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            "SELECT h.id, h.name FROM hospital h WHERE EXISTS (SELECT 1 FROM encounter_pending_assignment p WHERE p.hospital_id = h.id AND p.status = 'open' AND p.kind IN (?)) ORDER BY h.name, h.id",
            [self::CONFLICT_KINDS],
            [ArrayParameterType::STRING],
        );

        return array_map(static fn (array $row): array => ['id' => (int) $row['id'], 'name' => $row['name']], $rows);
    }

    #[\Override]
    public function countOf(int $hospitalId, ?array $schemas = null): int
    {
        return (int) $this->connection->fetchOne(
            "SELECT COUNT(*) FROM encounter_pending_assignment
              WHERE hospital_id = :hospital AND status = 'open' AND kind IN (:kinds) AND ".self::SCHEMA_FILTER,
            ['hospital' => $hospitalId, 'kinds' => self::CONFLICT_KINDS] + self::schemaParameters($schemas),
            ['kinds' => ArrayParameterType::STRING] + self::SCHEMA_TYPES,
        );
    }

    #[\Override]
    public function poolOf(array $hospitalIds, ?array $schemas = null): array
    {
        if ([] === $hospitalIds) {
            return [];
        }

        /** @var list<array{hospital_id: int|string, open: int|string, deferred: int|string, newest_open: ?string}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            "SELECT hospital_id,
                    COUNT(*) FILTER (WHERE status = 'open' AND kind IN (:kinds)) AS open,
                    COUNT(*) FILTER (WHERE status = 'deferred') AS deferred,
                    MAX(created_at) FILTER (WHERE status = 'open' AND kind IN (:kinds)) AS newest_open
             FROM encounter_pending_assignment
             WHERE hospital_id IN (:hospitals) AND (status = 'deferred' OR (status = 'open' AND kind IN (:kinds)))
               AND ".self::SCHEMA_FILTER.'
             GROUP BY hospital_id',
            ['hospitals' => $hospitalIds, 'kinds' => self::CONFLICT_KINDS] + self::schemaParameters($schemas),
            ['hospitals' => ArrayParameterType::INTEGER, 'kinds' => ArrayParameterType::STRING] + self::SCHEMA_TYPES,
        );

        $pool = [];
        foreach ($rows as $row) {
            $pool[(int) $row['hospital_id']] = [
                'open' => (int) $row['open'],
                'deferred' => (int) $row['deferred'],
                'newest_open' => null === $row['newest_open'] ? null : new \DateTimeImmutable($row['newest_open']),
            ];
        }

        return $pool;
    }

    #[\Override]
    public function conflictsOf(int $hospitalId, int $limit, ?array $schemas = null): array
    {
        /** @var list<array{id: int|string, exchange_schema: string, record_id: string, kind: string, import_id: int|string, import_name: string, created_at: string, candidates: string}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            'SELECT p.id, p.exchange_schema, p.record_id, p.kind, p.import_id, i.name AS import_name, p.created_at, p.candidates
             FROM encounter_pending_assignment p INNER JOIN import i ON i.id = p.import_id
             WHERE p.hospital_id = :hospital AND p.status = \'open\' AND p.kind IN (:kinds) AND '.self::SCHEMA_FILTER.'
             ORDER BY p.created_at DESC, p.id DESC
             LIMIT :limit',
            ['hospital' => $hospitalId, 'kinds' => self::CONFLICT_KINDS, 'limit' => $limit] + self::schemaParameters($schemas),
            ['kinds' => ArrayParameterType::STRING, 'limit' => ParameterType::INTEGER] + self::SCHEMA_TYPES,
        );

        $candidates = $this->candidates(array_column($rows, 'candidates', 'id'));

        return array_map(static fn (array $row): AssignmentConflict => new AssignmentConflict(
            id: (int) $row['id'],
            schema: $row['exchange_schema'],
            recordId: $row['record_id'],
            kind: AssignmentKind::from($row['kind']),
            importId: (int) $row['import_id'],
            importName: $row['import_name'],
            createdAt: new \DateTimeImmutable($row['created_at']),
            candidates: $candidates[(int) $row['id']],
        ), $rows);
    }

    #[\Override]
    public function conflict(int $hospitalId, int $pendingId, ?array $schemas = null): ?AssignmentConflictDetail
    {
        /** @var array{id: int|string, exchange_schema: string, record_id: string, kind: string, import_id: int|string, import_name: string, created_at: string, candidates: string, case_key: ?string, requested_at: ?string, allocation_id: int|string|null}|false $row */
        $row = $this->connection->fetchAssociative(
            'SELECT p.id, p.exchange_schema, p.record_id, p.kind, p.import_id, i.name AS import_name, p.created_at, p.candidates, p.case_key, p.requested_at, p.allocation_id
             FROM encounter_pending_assignment p INNER JOIN import i ON i.id = p.import_id
             WHERE p.id = :pending AND p.hospital_id = :hospital AND p.status = \'open\' AND p.kind IN (:kinds) AND '.self::SCHEMA_FILTER,
            ['pending' => $pendingId, 'hospital' => $hospitalId, 'kinds' => self::CONFLICT_KINDS] + self::schemaParameters($schemas),
            ['kinds' => ArrayParameterType::STRING] + self::SCHEMA_TYPES,
        );
        if (false === $row) {
            return null;
        }

        /** @var list<array{encounter_id: int, reason: string}> $candidates */
        $candidates = json_decode($row['candidates'], true, flags: \JSON_THROW_ON_ERROR);
        $encounterIds = array_map(static fn (array $candidate): int => $candidate['encounter_id'], $candidates);
        $encounters = $this->encounters($encounterIds);
        $links = $this->links->forEncounters(array_keys($encounters));
        $allocationIds = array_filter([null === $row['allocation_id'] ? null : (int) $row['allocation_id'], ...array_map(static fn (array $encounter): ?int => $encounter['allocation_id'], $encounters)]);
        $allocations = $this->allocations(array_values(array_unique($allocationIds)));

        return new AssignmentConflictDetail(
            id: (int) $row['id'],
            schema: $row['exchange_schema'],
            recordId: $row['record_id'],
            kind: AssignmentKind::from($row['kind']),
            importId: (int) $row['import_id'],
            importName: $row['import_name'],
            createdAt: new \DateTimeImmutable($row['created_at']),
            caseKey: $row['case_key'],
            requestedAt: null === $row['requested_at'] ? null : new \DateTimeImmutable($row['requested_at']),
            requestedAllocation: null === $row['allocation_id'] ? null : ($allocations[(int) $row['allocation_id']] ?? null),
            candidates: array_map(static function (array $candidate) use ($encounters, $links, $allocations): AssignmentCandidateDetail {
                $id = $candidate['encounter_id'];
                $reason = CandidateReason::from($candidate['reason']);
                if (!isset($encounters[$id])) {
                    return new AssignmentCandidateDetail($id, $reason, null, null, null, null, null, null);
                }

                $encounter = $encounters[$id];
                $allocationId = $encounter['allocation_id'];

                return new AssignmentCandidateDetail(
                    encounterId: $id,
                    reason: $reason,
                    link: $links[$id] ?? null,
                    anchorAt: $encounter['anchor_at'],
                    age: $encounter['age'],
                    gender: $encounter['gender'],
                    caseKey: $encounter['case_key'],
                    allocation: null === $allocationId ? null : ($allocations[$allocationId] ?? null),
                );
            }, $candidates),
        );
    }

    #[\Override]
    public function nextOpenAfter(int $hospitalId, int $pendingId, ?array $schemas = null): ?int
    {
        /** @var list<int|string> $ids */
        $ids = $this->connection->fetchFirstColumn(
            'SELECT id FROM encounter_pending_assignment
             WHERE hospital_id = :hospital AND status = \'open\' AND kind IN (:kinds) AND '.self::SCHEMA_FILTER.'
             ORDER BY created_at DESC, id DESC',
            ['hospital' => $hospitalId, 'kinds' => self::CONFLICT_KINDS] + self::schemaParameters($schemas),
            ['kinds' => ArrayParameterType::STRING] + self::SCHEMA_TYPES,
        );
        $ids = array_map(intval(...), $ids);
        $others = array_values(array_filter($ids, static fn (int $id): bool => $id !== $pendingId));
        if ([] === $others) {
            return null;
        }

        $position = array_search($pendingId, $ids, true);
        if (false === $position) {
            return $others[0];
        }

        // The next one in list order, or the first one again after the last.
        return $ids[$position + 1] ?? $others[0];
    }

    #[\Override]
    public function progressOf(int $hospitalId, ?array $schemas = null): array
    {
        $decided = (int) $this->connection->fetchOne(
            'SELECT COUNT(DISTINCT (d.exchange_schema, d.record_id))
               FROM encounter_assignment_decision d
              WHERE d.hospital_id = :hospital AND '.str_replace('exchange_schema', 'd.exchange_schema', self::SCHEMA_FILTER)."
                AND NOT EXISTS (
                    SELECT 1 FROM encounter_pending_assignment p
                     WHERE p.exchange_schema = d.exchange_schema AND p.record_id = d.record_id AND p.status = 'open'
                )",
            ['hospital' => $hospitalId] + self::schemaParameters($schemas),
            self::SCHEMA_TYPES,
        );

        return ['conflicts' => $this->countOf($hospitalId, $schemas) + $decided, 'decided' => $decided];
    }

    #[\Override]
    public function countDeferredOf(int $hospitalId, ?array $schemas = null): int
    {
        return (int) $this->connection->fetchOne(
            "SELECT COUNT(*) FROM encounter_pending_assignment WHERE hospital_id = :hospital AND status = 'deferred' AND ".self::SCHEMA_FILTER,
            ['hospital' => $hospitalId] + self::schemaParameters($schemas),
            self::SCHEMA_TYPES,
        );
    }

    #[\Override]
    public function deferredOf(int $hospitalId, int $limit, ?array $schemas = null): array
    {
        /** @var list<array{id: int|string, exchange_schema: string, record_id: string, seen_kind: string, import_id: int|string, import_name: string, seen_candidates: string, decided_by: ?string, decided_at: string}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            'SELECT p.id, p.exchange_schema, p.record_id, p.seen_kind, p.import_id, i.name AS import_name, p.seen_candidates, u.username AS decided_by, p.decided_at
             FROM encounter_pending_assignment p
             INNER JOIN import i ON i.id = p.import_id
             LEFT JOIN "user" u ON u.id = p.decided_by_id
             WHERE p.hospital_id = :hospital AND p.status = \'deferred\' AND '.self::SCHEMA_FILTER.'
             ORDER BY p.decided_at DESC, p.id DESC
             LIMIT :limit',
            ['hospital' => $hospitalId, 'limit' => $limit] + self::schemaParameters($schemas),
            ['limit' => ParameterType::INTEGER] + self::SCHEMA_TYPES,
        );

        $candidates = $this->candidates(array_column($rows, 'seen_candidates', 'id'));

        return array_map(static fn (array $row): DeferredAssignment => new DeferredAssignment(
            id: (int) $row['id'],
            schema: $row['exchange_schema'],
            recordId: $row['record_id'],
            kind: AssignmentKind::from($row['seen_kind']),
            importId: (int) $row['import_id'],
            importName: $row['import_name'],
            candidates: $candidates[(int) $row['id']],
            decidedBy: $row['decided_by'],
            decidedAt: new \DateTimeImmutable($row['decided_at']),
        ), $rows);
    }

    /**
     * @param list<string>|null $schemas
     *
     * @return array{every_schema: bool, schemas: list<string>}
     */
    private static function schemaParameters(?array $schemas): array
    {
        return ['every_schema' => null === $schemas, 'schemas' => $schemas ?? []];
    }

    /**
     * Candidates of each row with the anchor of their encounter (null when it is gone) and its record page link.
     *
     * @param array<int|string, string> $json candidates JSON by row id
     *
     * @return array<int, list<AssignmentConflictCandidate>>
     */
    private function candidates(array $json): array
    {
        $decoded = [];
        $encounterIds = [];
        foreach ($json as $id => $candidatesJson) {
            /** @var list<array{encounter_id: int, reason: string}> $candidates */
            $candidates = json_decode($candidatesJson, true, flags: \JSON_THROW_ON_ERROR);
            $decoded[(int) $id] = $candidates;
            foreach ($candidates as $candidate) {
                $encounterIds[$candidate['encounter_id']] = $candidate['encounter_id'];
            }
        }

        $anchors = $this->anchors(array_values($encounterIds));
        $links = $this->links->forEncounters(array_keys($anchors));

        return array_map(static fn (array $candidates): array => array_map(static fn (array $candidate): AssignmentConflictCandidate => new AssignmentConflictCandidate(
            encounterId: $candidate['encounter_id'],
            reason: CandidateReason::from($candidate['reason']),
            link: $links[$candidate['encounter_id']] ?? null,
            anchorAt: $anchors[$candidate['encounter_id']] ?? null,
        ), $candidates), $decoded);
    }

    /**
     * Core data of the encounters that still exist, by id (#1402).
     *
     * @param list<int> $encounterIds
     *
     * @return array<int, array{anchor_at: \DateTimeImmutable, age: int, gender: string, case_key: string, allocation_id: ?int}>
     */
    private function encounters(array $encounterIds): array
    {
        if ([] === $encounterIds) {
            return [];
        }

        /** @var list<array{id: int|string, anchor_at: string, age: int|string, gender: string, case_key: string, allocation_id: int|string|null}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            'SELECT id, anchor_at, age, gender, case_key, allocation_id FROM encounter WHERE id IN (?)',
            [$encounterIds],
            [ArrayParameterType::INTEGER],
        );

        $encounters = [];
        foreach ($rows as $row) {
            $encounters[(int) $row['id']] = [
                'anchor_at' => new \DateTimeImmutable($row['anchor_at']),
                'age' => (int) $row['age'],
                'gender' => $row['gender'],
                'case_key' => $row['case_key'],
                'allocation_id' => null === $row['allocation_id'] ? null : (int) $row['allocation_id'],
            ];
        }

        return $encounters;
    }

    /**
     * @param list<int> $allocationIds
     *
     * @return array<int, ConflictAllocation> by id, of the allocations that still exist
     */
    private function allocations(array $allocationIds): array
    {
        if ([] === $allocationIds) {
            return [];
        }

        /** @var list<array{id: int|string, public_id: string, arrival_at: string}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            'SELECT id, public_id, arrival_at FROM allocation WHERE id IN (?)',
            [$allocationIds],
            [ArrayParameterType::INTEGER],
        );

        $allocations = [];
        foreach ($rows as $row) {
            $allocations[(int) $row['id']] = new ConflictAllocation((int) $row['id'], $row['public_id'], new \DateTimeImmutable($row['arrival_at']));
        }

        return $allocations;
    }

    /**
     * @param list<int> $encounterIds
     *
     * @return array<int, \DateTimeImmutable> anchor by id of the encounters that still exist
     */
    private function anchors(array $encounterIds): array
    {
        if ([] === $encounterIds) {
            return [];
        }

        /** @var array<int|string, string> $rows */
        $rows = $this->connection->fetchAllKeyValue(
            'SELECT id, anchor_at FROM encounter WHERE id IN (?)',
            [$encounterIds],
            [ArrayParameterType::INTEGER],
        );

        $anchors = [];
        foreach ($rows as $id => $anchorAt) {
            $anchors[(int) $id] = new \DateTimeImmutable($anchorAt);
        }

        return $anchors;
    }
}
