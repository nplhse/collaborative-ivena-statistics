<?php

declare(strict_types=1);

namespace App\Statistics\Infrastructure\Query;

use App\Allocation\Application\Identity\AllocationIdentityKey;
use App\Statistics\Application\Contract\AllocationDuplicateReaderInterface;
use App\Statistics\Application\Projection\DeduplicationStrategy;
use Doctrine\DBAL\Connection;

/**
 * Duplicate detection of AllocationProjectionDeduplicator:
 * - ENR strategy: same hospital_id + case_id_hash + event fingerprint (IVENA enr alone is
 *   not unique per hospital — numbers reset or repeat across years; only rows with identical
 *   case event data are treated as re-import duplicates).
 * - Fingerprint strategy: same content fingerprint when case_id_hash IS NULL.
 *
 * Keeper per group (documented business rule):
 * 1. Newest import (import.created_at DESC, import.id DESC) — latest IVENA export wins.
 * 2. Most complete row (optional fields: notes, assessment, secondary indication, occasion, infection).
 * 3. Lowest allocation.id as stable tiebreaker.
 */
final readonly class AllocationDuplicateQuery implements AllocationDuplicateReaderInterface
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    #[\Override]
    public function countDuplicateRows(DeduplicationStrategy $strategy, ?int $hospitalId): int
    {
        return (int) $this->connection->fetchOne(
            sprintf('SELECT COUNT(*) FROM (%s) duplicates', $this->duplicateRowsSubquery($strategy, $hospitalId)),
        );
    }

    #[\Override]
    public function countDuplicateGroups(DeduplicationStrategy $strategy, ?int $hospitalId): int
    {
        $partitionExpr = $this->partitionKeyExpression($strategy);
        $where = $this->allocationFilterClause($strategy, $hospitalId);

        return (int) $this->connection->fetchOne(
            <<<SQL
SELECT COUNT(*) FROM (
    SELECT 1
    FROM allocation a
    INNER JOIN import i ON i.id = a.import_id
    WHERE {$where}
    GROUP BY {$partitionExpr}
    HAVING COUNT(*) > 1
) grouped
SQL
        );
    }

    #[\Override]
    public function sampleDuplicateIds(DeduplicationStrategy $strategy, ?int $hospitalId, int $limit): array
    {
        /** @var list<int|string> $rows */
        $rows = $this->connection->fetchFirstColumn(
            sprintf(
                'SELECT id FROM (%s) duplicates ORDER BY id ASC LIMIT %d',
                $this->duplicateRowsSubquery($strategy, $hospitalId),
                $limit,
            ),
        );

        return array_map(static fn (int|string $id): int => (int) $id, $rows);
    }

    #[\Override]
    public function duplicateAllocationIds(?int $hospitalId): array
    {
        $sql = sprintf(
            <<<'SQL'
SELECT id FROM (
    %s
    UNION ALL
    %s
) all_duplicates
ORDER BY id ASC
SQL,
            $this->duplicateRowsSubquery(DeduplicationStrategy::Enr, $hospitalId),
            $this->duplicateRowsSubquery(DeduplicationStrategy::Fingerprint, $hospitalId),
        );

        /** @var list<int|string> $rows */
        $rows = $this->connection->fetchFirstColumn($sql);

        return array_map(static fn (int|string $id): int => (int) $id, $rows);
    }

    #[\Override]
    public function countAllocationsOfImport(array $allocationIds, int $importId): int
    {
        $placeholders = implode(', ', array_fill(0, \count($allocationIds), '?'));

        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM allocation WHERE id IN ('.$placeholders.') AND import_id = ?',
            [...$allocationIds, $importId],
        );
    }

    #[\Override]
    public function countEnrHashGroupsSpanningMultipleYears(?int $hospitalId): int
    {
        $hospitalFilter = null !== $hospitalId
            ? ' AND a.hospital_id = '.$hospitalId
            : '';

        return (int) $this->connection->fetchOne(
            <<<SQL
SELECT COUNT(*) FROM (
    SELECT 1
    FROM allocation a
    WHERE a.case_id_hash IS NOT NULL{$hospitalFilter}
    GROUP BY a.hospital_id, a.case_id_hash
    HAVING COUNT(DISTINCT EXTRACT(YEAR FROM a.created_at)) > 1
) spanning_years
SQL
        );
    }

    #[\Override]
    public function countOrphanProjections(): int
    {
        return (int) $this->connection->fetchOne(
            <<<'SQL'
SELECT COUNT(*)
FROM allocation_stats_projection p
WHERE NOT EXISTS (
    SELECT 1 FROM allocation a WHERE a.id = p.id
)
SQL
        );
    }

    #[\Override]
    public function assessmentIdsOfAllocations(array $allocationIds): array
    {
        if ([] === $allocationIds) {
            return [];
        }

        $placeholders = implode(', ', array_fill(0, \count($allocationIds), '?'));

        /** @var list<int|string> $rows */
        $rows = $this->connection->fetchFirstColumn(
            'SELECT DISTINCT assessment_id FROM allocation WHERE id IN ('.$placeholders.') AND assessment_id IS NOT NULL',
            $allocationIds,
        );

        return array_map(static fn (int|string $id): int => (int) $id, $rows);
    }

    private function duplicateRowsSubquery(DeduplicationStrategy $strategy, ?int $hospitalId): string
    {
        $partitionExpr = $this->partitionKeyExpression($strategy);
        $where = $this->allocationFilterClause($strategy, $hospitalId);

        return <<<SQL
SELECT ranked.id
FROM (
    SELECT
        a.id,
        ROW_NUMBER() OVER (
            PARTITION BY {$partitionExpr}
            ORDER BY
                i.created_at DESC,
                i.id DESC,
                (
                    CASE WHEN a.notes IS NOT NULL AND a.notes <> '' THEN 1 ELSE 0 END
                    + CASE WHEN a.assessment_id IS NOT NULL THEN 1 ELSE 0 END
                    + CASE WHEN a.secondary_indication_raw_id IS NOT NULL THEN 1 ELSE 0 END
                    + CASE WHEN a.occasion_id IS NOT NULL THEN 1 ELSE 0 END
                    + CASE WHEN a.infection_id IS NOT NULL THEN 1 ELSE 0 END
                ) DESC,
                a.id ASC
        ) AS rn
    FROM allocation a
    INNER JOIN import i ON i.id = a.import_id
    WHERE {$where}
) ranked
WHERE ranked.rn > 1
SQL;
    }

    private function allocationFilterClause(DeduplicationStrategy $strategy, ?int $hospitalId): string
    {
        $clauses = [$this->strategyWhereClause($strategy)];

        if (null !== $hospitalId) {
            $clauses[] = 'a.hospital_id = '.$hospitalId;
        }

        return implode(' AND ', $clauses);
    }

    private function strategyWhereClause(DeduplicationStrategy $strategy): string
    {
        return DeduplicationStrategy::Enr === $strategy
            ? 'a.case_id_hash IS NOT NULL'
            : 'a.case_id_hash IS NULL';
    }

    private function partitionKeyExpression(DeduplicationStrategy $strategy): string
    {
        if (DeduplicationStrategy::Enr === $strategy) {
            return 'a.hospital_id, a.case_id_hash, '.$this->eventFingerprintExpression('a');
        }

        return $this->eventFingerprintExpression('a');
    }

    /**
     * Stable identity of the underlying IVENA case event (independent of import / surrogate id). Shared with
     * the carry-over of match decisions (ADR 050), see AllocationIdentityKey.
     */
    private function eventFingerprintExpression(string $alias): string
    {
        return AllocationIdentityKey::eventFingerprintSql($alias);
    }
}
