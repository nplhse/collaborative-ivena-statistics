<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Infrastructure\Matching\CarryOver;

use App\Allocation\Application\Identity\AllocationIdentityKey;
use Cois\Plugin\EdVisit\Application\Matching\CarryOverResult;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;

/**
 * SQL of the carry-over of match decisions and validation items (ADR 050, #2108): keeps the manual decisions and
 * the match validation items of an allocation import before its rerun removes them (`encounter_match_carry_over`,
 * `encounter_match_carry_over_item`, `encounter_match_carry_over_validation_item`), finds the new allocations with
 * the same carry-over key (AllocationIdentityKey) and stores the report of the restore.
 */
final readonly class MatchCarryOverStore
{
    /** Manual decisions (MatchStatus::isManual()); written into the SQL, they are constants. */
    private const string DECISIONS = "'confirmed', 'rejected'";

    /** @psalm-suppress PossiblyUnusedMethod Autowired. */
    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * Keeps the manual decisions of the import's allocations, or of the given allocations (of other imports, which
     * the deduplication after this import is about to delete, E6), in the carry-over of the import. A carry-over that
     * is still pending (an earlier attempt failed, or a rerun and a deduplication in one run) is added to: an entry is
     * only replaced by a decision on the same key and encounter that exists now. A restored carry-over starts again.
     *
     * @param list<string>   $days          arrival days of the allocations
     * @param list<int>|null $allocationIds the allocations to keep the decisions of; null for those of the import
     */
    public function keep(int $importId, int $hospitalId, array $days, \DateTimeImmutable $now, ?array $allocationIds = null): void
    {
        $carryOverId = (int) $this->connection->fetchOne(
            <<<'SQL'
INSERT INTO encounter_match_carry_over (import_id, hospital_id, days, prepared_at)
VALUES (:import, :hospital, CAST(:days AS jsonb), :now)
ON CONFLICT (import_id) DO UPDATE SET
    days = CASE WHEN encounter_match_carry_over.restored_at IS NULL
        THEN (
            SELECT COALESCE(jsonb_agg(DISTINCT day ORDER BY day), '[]'::jsonb)
            FROM jsonb_array_elements_text(encounter_match_carry_over.days || EXCLUDED.days) AS day
        )
        ELSE EXCLUDED.days END,
    prepared_at = CASE WHEN encounter_match_carry_over.restored_at IS NULL
        THEN encounter_match_carry_over.prepared_at ELSE EXCLUDED.prepared_at END,
    restored_at = NULL,
    restored = 0,
    dropped = 0,
    ambiguous = 0,
    validation_restored = 0,
    validation_dropped = 0,
    validation_ambiguous = 0
RETURNING id
SQL,
            ['import' => $importId, 'hospital' => $hospitalId, 'days' => json_encode($days, \JSON_THROW_ON_ERROR), 'now' => $now],
            ['import' => Types::INTEGER, 'hospital' => Types::INTEGER, 'days' => Types::STRING, 'now' => Types::DATETIME_IMMUTABLE],
        );

        $fingerprint = AllocationIdentityKey::eventFingerprintSql('a');
        $decisions = self::DECISIONS;
        [$scope, $source, $sourceType] = null === $allocationIds
            ? ['a.import_id = :source', $importId, Types::INTEGER]
            : ['a.id = ANY(CAST(:source AS INT[]))', '{'.implode(',', array_map(intval(...), $allocationIds)).'}', Types::STRING];
        $parameters = ['carry_over' => $carryOverId, 'source' => $source];
        $types = ['carry_over' => Types::INTEGER, 'source' => $sourceType];

        $this->connection->executeStatement(
            <<<SQL
DELETE FROM encounter_match_carry_over_item i
USING encounter_match m
JOIN allocation a ON a.id = m.allocation_id
WHERE i.carry_over_id = :carry_over
  AND {$scope}
  AND m.status IN ({$decisions})
  AND i.encounter_id = m.encounter_id
  AND i.event_fingerprint = {$fingerprint}
  AND i.case_id_hash IS NOT DISTINCT FROM a.case_id_hash
SQL,
            $parameters,
            $types,
        );

        $this->connection->executeStatement(
            <<<SQL
INSERT INTO encounter_match_carry_over_item (
    carry_over_id, case_id_hash, event_fingerprint, source_allocation_id, encounter_id, status, conflict, score, points,
    contributions, pass, matcher_version, time_anchor, time_difference_minutes, plausibility_snapshot_id,
    plausibility_level, plausibility_decisive, decided_by_id, decided_at, created_at
)
SELECT
    :carry_over, a.case_id_hash, {$fingerprint}, a.id, m.encounter_id, m.status, m.conflict, m.score, m.points,
    m.contributions, m.pass, m.matcher_version, m.time_anchor, m.time_difference_minutes, m.plausibility_snapshot_id,
    m.plausibility_level, m.plausibility_decisive, m.decided_by_id, COALESCE(m.decided_at, m.created_at), m.created_at
FROM encounter_match m
JOIN allocation a ON a.id = m.allocation_id
WHERE {$scope}
  AND m.status IN ({$decisions})
SQL,
            $parameters,
            $types,
        );

        $this->keepValidationItems($scope, $parameters, $types);
    }

    /**
     * Keeps the match validation items of the import's allocations (with or without verdict), which the rerun would
     * remove by cascade. An entry of a pending carry-over is replaced by the item now in the same sample and position.
     */
    /**
     * @param array<string, int|string> $parameters carry_over and source
     * @param array<string, string>     $types
     */
    private function keepValidationItems(string $scope, array $parameters, array $types): void
    {
        $fingerprint = AllocationIdentityKey::eventFingerprintSql('a');

        $this->connection->executeStatement(
            <<<SQL
DELETE FROM encounter_match_carry_over_validation_item k
USING encounter_validation_item v
JOIN allocation a ON a.id = v.allocation_id
WHERE k.carry_over_id = :carry_over
  AND {$scope}
  AND k.sample_id = v.sample_id
  AND k.position = v.position
SQL,
            $parameters,
            $types,
        );

        $this->connection->executeStatement(
            <<<SQL
INSERT INTO encounter_match_carry_over_validation_item (
    carry_over_id, case_id_hash, event_fingerprint, source_item_id, source_allocation_id, sample_id, position, stratum,
    band, encounter_id, sampled_status, score, points, pass, matcher_version, plausibility_snapshot_id,
    plausibility_decisive, verdict, replacement_encounter_id, decided_by_id, decided_at
)
SELECT
    :carry_over, a.case_id_hash, {$fingerprint}, v.id, a.id, v.sample_id, v.position, v.stratum,
    v.band, v.encounter_id, v.sampled_status, v.score, v.points, v.pass, v.matcher_version, v.plausibility_snapshot_id,
    v.plausibility_decisive, v.verdict, v.replacement_encounter_id, v.decided_by_id, v.decided_at
FROM encounter_validation_item v
JOIN allocation a ON a.id = v.allocation_id
WHERE {$scope}
SQL,
            $parameters,
            $types,
        );
    }

    /**
     * The carry-over of the import that waits for a successful run.
     *
     * @return array{id: int, hospitalId: int, days: list<string>, preparedAt: \DateTimeImmutable}|null
     */
    public function pending(int $importId): ?array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT id, hospital_id, days, prepared_at FROM encounter_match_carry_over WHERE import_id = :import AND restored_at IS NULL',
            ['import' => $importId],
            ['import' => Types::INTEGER],
        );
        if (false === $row) {
            return null;
        }

        /** @var list<string> $days */
        $days = json_decode((string) $row['days'], true, 512, \JSON_THROW_ON_ERROR);

        return [
            'id' => (int) $row['id'],
            'hospitalId' => (int) $row['hospital_id'],
            'days' => $days,
            'preparedAt' => new \DateTimeImmutable((string) $row['prepared_at']),
        ];
    }

    /**
     * @return list<CarryOverItem>
     */
    public function items(int $carryOverId): array
    {
        $rows = $this->connection->fetchAllAssociative(
            <<<'SQL'
SELECT id, source_allocation_id, encounter_id, status, conflict, score, points, contributions, pass, matcher_version,
       time_anchor, time_difference_minutes, plausibility_snapshot_id, plausibility_level, plausibility_decisive,
       decided_by_id, decided_at, created_at
FROM encounter_match_carry_over_item
WHERE carry_over_id = :carry_over
ORDER BY id
SQL,
            ['carry_over' => $carryOverId],
            ['carry_over' => Types::INTEGER],
        );

        return array_map(CarryOverItem::fromRow(...), $rows);
    }

    /**
     * @return list<CarryOverValidationItem>
     */
    public function validationItems(int $carryOverId): array
    {
        $rows = $this->connection->fetchAllAssociative(
            <<<'SQL'
SELECT id, source_item_id, source_allocation_id, sample_id, position, stratum, band, encounter_id, sampled_status, score,
       points, pass, matcher_version, plausibility_snapshot_id, plausibility_decisive, verdict, replacement_encounter_id,
       decided_by_id, decided_at
FROM encounter_match_carry_over_validation_item
WHERE carry_over_id = :carry_over
ORDER BY id
SQL,
            ['carry_over' => $carryOverId],
            ['carry_over' => Types::INTEGER],
        );

        return array_map(CarryOverValidationItem::fromRow(...), $rows);
    }

    /**
     * The allocations of the hospital with the carry-over key of each item, among the given arrival days (the key
     * contains the arrival time, so a matching allocation arrives on one of the days of the removed ones).
     *
     * @param list<string> $days
     * @param bool         $validation the validation items instead of the link decisions
     *
     * @return array<int, list<int>> allocation ids by item id; items without allocation are missing
     */
    public function targets(int $carryOverId, int $hospitalId, array $days, bool $validation = false): array
    {
        $table = $validation ? 'encounter_match_carry_over_validation_item' : 'encounter_match_carry_over_item';
        if ([] === $days) {
            return [];
        }

        sort($days);
        $fingerprint = AllocationIdentityKey::eventFingerprintSql('a');
        $rows = $this->connection->fetchAllAssociative(
            <<<SQL
SELECT i.id AS item_id, a.id AS allocation_id
FROM {$table} i
JOIN allocation a
  ON a.hospital_id = :hospital
 AND a.arrival_at >= CAST(:from AS date)
 AND a.arrival_at < CAST(:to AS date) + 1
 AND a.case_id_hash IS NOT DISTINCT FROM i.case_id_hash
 AND {$fingerprint} = i.event_fingerprint
WHERE i.carry_over_id = :carry_over
ORDER BY i.id, a.id
SQL,
            ['carry_over' => $carryOverId, 'hospital' => $hospitalId, 'from' => $days[0], 'to' => $days[\count($days) - 1]],
            ['carry_over' => Types::INTEGER, 'hospital' => Types::INTEGER, 'from' => Types::STRING, 'to' => Types::STRING],
        );

        $targets = [];
        foreach ($rows as $row) {
            $targets[(int) $row['item_id']][] = (int) $row['allocation_id'];
        }

        return $targets;
    }

    /**
     * Ends the carry-over: its items go, the report stays for the import page.
     */
    public function finish(int $carryOverId, CarryOverResult $result, \DateTimeImmutable $now): void
    {
        foreach (['encounter_match_carry_over_item', 'encounter_match_carry_over_validation_item'] as $table) {
            $this->connection->executeStatement(
                sprintf('DELETE FROM %s WHERE carry_over_id = :carry_over', $table),
                ['carry_over' => $carryOverId],
                ['carry_over' => Types::INTEGER],
            );
        }
        $this->connection->executeStatement(
            <<<'SQL'
UPDATE encounter_match_carry_over
SET restored_at = :now, restored = :restored, dropped = :dropped, ambiguous = :ambiguous,
    validation_restored = :validation_restored, validation_dropped = :validation_dropped,
    validation_ambiguous = :validation_ambiguous
WHERE id = :carry_over
SQL,
            [
                'now' => $now,
                'restored' => $result->restored,
                'dropped' => $result->dropped,
                'ambiguous' => $result->ambiguous,
                'validation_restored' => $result->validationRestored,
                'validation_dropped' => $result->validationDropped,
                'validation_ambiguous' => $result->validationAmbiguous,
                'carry_over' => $carryOverId,
            ],
            ['now' => Types::DATETIME_IMMUTABLE, 'carry_over' => Types::INTEGER],
        );
    }

    /**
     * Ends the pending carry-overs prepared before $cutoff without restore: their decisions count as dropped.
     */
    public function expire(\DateTimeImmutable $cutoff, \DateTimeImmutable $now): void
    {
        $this->connection->executeStatement(
            <<<'SQL'
UPDATE encounter_match_carry_over c
SET restored_at = :now,
    restored = 0,
    dropped = (SELECT COUNT(*) FROM encounter_match_carry_over_item i WHERE i.carry_over_id = c.id),
    ambiguous = 0,
    validation_restored = 0,
    validation_dropped = (SELECT COUNT(*) FROM encounter_match_carry_over_validation_item v WHERE v.carry_over_id = c.id),
    validation_ambiguous = 0
WHERE c.restored_at IS NULL AND c.prepared_at < :cutoff
SQL,
            ['now' => $now, 'cutoff' => $cutoff],
            ['now' => Types::DATETIME_IMMUTABLE, 'cutoff' => Types::DATETIME_IMMUTABLE],
        );
        foreach (['encounter_match_carry_over_item', 'encounter_match_carry_over_validation_item'] as $table) {
            $this->connection->executeStatement(
                sprintf('DELETE FROM %s i USING encounter_match_carry_over c WHERE i.carry_over_id = c.id AND c.restored_at IS NOT NULL', $table),
            );
        }
    }
}
