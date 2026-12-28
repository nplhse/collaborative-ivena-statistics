<?php

declare(strict_types=1);

namespace App\Allocation\Infrastructure\Repository;

use App\Allocation\Application\Contracts\IndicationNormalizedBackfillStoreInterface;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * Reads and writes the rows of the normalized indication backfill (ADR 009). Counts in a dry run use the same match
 * conditions as the updates.
 */
#[AsAlias(IndicationNormalizedBackfillStoreInterface::class)]
final readonly class IndicationNormalizedBackfillStore implements IndicationNormalizedBackfillStoreInterface
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * The imports whose projection rows a rebuild after the backfill has to refresh.
     *
     * @return list<int> ascending
     */
    #[\Override]
    public function importIdsWithAllocations(): array
    {
        /** @var list<int|string> $rows */
        $rows = $this->connection->fetchFirstColumn('SELECT DISTINCT import_id FROM allocation ORDER BY import_id ASC');

        return array_map(static fn (int|string $value): int => (int) $value, $rows);
    }

    #[\Override]
    public function syncRawNormalizedFromTargetForRawId(int $indicationRawId): void
    {
        $this->connection->executeStatement(
            <<<'SQL'
UPDATE indication_raw r
SET normalized_id = r.target_id
WHERE r.id = :rawId
  AND r.normalized_id IS NULL
  AND r.target_id IS NOT NULL
SQL,
            ['rawId' => $indicationRawId],
        );
    }

    #[\Override]
    public function updateAllocationPrimaryForRawId(int $indicationRawId): int
    {
        return (int) $this->connection->executeStatement(
            <<<'SQL'
UPDATE allocation a
SET indication_normalized_id = COALESCE(r.normalized_id, r.target_id)
FROM indication_raw r
WHERE r.id = a.indication_raw_id
  AND r.id = :rawId
  AND a.indication_normalized_id IS DISTINCT FROM COALESCE(r.normalized_id, r.target_id)
  AND COALESCE(r.normalized_id, r.target_id) IS NOT NULL
SQL,
            ['rawId' => $indicationRawId],
        );
    }

    #[\Override]
    public function updateAllocationSecondaryForRawId(int $indicationRawId): int
    {
        return (int) $this->connection->executeStatement(
            <<<'SQL'
UPDATE allocation a
SET secondary_indication_normalized_id = COALESCE(r.normalized_id, r.target_id)
FROM indication_raw r
WHERE r.id = a.secondary_indication_raw_id
  AND r.id = :rawId
  AND a.secondary_indication_normalized_id IS DISTINCT FROM COALESCE(r.normalized_id, r.target_id)
  AND COALESCE(r.normalized_id, r.target_id) IS NOT NULL
SQL,
            ['rawId' => $indicationRawId],
        );
    }

    #[\Override]
    public function updateMciCasesForRawId(int $indicationRawId): int
    {
        return (int) $this->connection->executeStatement(
            <<<'SQL'
UPDATE mci_case m
SET indication_normalized_id = COALESCE(r.normalized_id, r.target_id)
FROM indication_raw r
WHERE r.id = m.indication_raw_id
  AND r.id = :rawId
  AND m.indication_normalized_id IS DISTINCT FROM COALESCE(r.normalized_id, r.target_id)
  AND COALESCE(r.normalized_id, r.target_id) IS NOT NULL
SQL,
            ['rawId' => $indicationRawId],
        );
    }

    #[\Override]
    public function updateProjectionForRawId(int $indicationRawId): int
    {
        $primary = (int) $this->connection->executeStatement(
            <<<'SQL'
UPDATE allocation_stats_projection p
SET indication_normalized_id = COALESCE(r.normalized_id, r.target_id)
FROM allocation a
INNER JOIN indication_raw r ON r.id = a.indication_raw_id
WHERE p.id = a.id
  AND r.id = :rawId
  AND COALESCE(r.normalized_id, r.target_id) IS NOT NULL
SQL,
            ['rawId' => $indicationRawId],
        );

        $secondary = (int) $this->connection->executeStatement(
            <<<'SQL'
UPDATE allocation_stats_projection p
SET secondary_indication_normalized_id = COALESCE(r.normalized_id, r.target_id)
FROM allocation a
INNER JOIN indication_raw r ON r.id = a.secondary_indication_raw_id
WHERE p.id = a.id
  AND r.id = :rawId
  AND COALESCE(r.normalized_id, r.target_id) IS NOT NULL
SQL,
            ['rawId' => $indicationRawId],
        );

        return $primary + $secondary;
    }

    #[\Override]
    public function countOrUpdateRawNormalizedFromTarget(bool $dryRun): int
    {
        $sql = <<<'SQL'
UPDATE indication_raw r
SET normalized_id = r.target_id
WHERE r.normalized_id IS NULL
  AND r.target_id IS NOT NULL
SQL;

        if ($dryRun) {
            return (int) $this->connection->fetchOne(
                'SELECT COUNT(*) FROM indication_raw r WHERE r.normalized_id IS NULL AND r.target_id IS NOT NULL',
            );
        }

        return (int) $this->connection->executeStatement($sql);
    }

    #[\Override]
    public function countOrUpdateAllocationPrimary(bool $dryRun): int
    {
        $matchSql = <<<'SQL'
SELECT COUNT(*)
FROM allocation a
INNER JOIN indication_raw r ON r.id = a.indication_raw_id
WHERE a.indication_normalized_id IS NULL
  AND COALESCE(r.normalized_id, r.target_id) IS NOT NULL
SQL;

        $updateSql = <<<'SQL'
UPDATE allocation a
SET indication_normalized_id = COALESCE(r.normalized_id, r.target_id)
FROM indication_raw r
WHERE r.id = a.indication_raw_id
  AND a.indication_normalized_id IS NULL
  AND COALESCE(r.normalized_id, r.target_id) IS NOT NULL
SQL;

        if ($dryRun) {
            return (int) $this->connection->fetchOne($matchSql);
        }

        return (int) $this->connection->executeStatement($updateSql);
    }

    #[\Override]
    public function countOrUpdateAllocationSecondary(bool $dryRun): int
    {
        $matchSql = <<<'SQL'
SELECT COUNT(*)
FROM allocation a
INNER JOIN indication_raw r ON r.id = a.secondary_indication_raw_id
WHERE a.secondary_indication_normalized_id IS NULL
  AND COALESCE(r.normalized_id, r.target_id) IS NOT NULL
SQL;

        $updateSql = <<<'SQL'
UPDATE allocation a
SET secondary_indication_normalized_id = COALESCE(r.normalized_id, r.target_id)
FROM indication_raw r
WHERE r.id = a.secondary_indication_raw_id
  AND a.secondary_indication_normalized_id IS NULL
  AND COALESCE(r.normalized_id, r.target_id) IS NOT NULL
SQL;

        if ($dryRun) {
            return (int) $this->connection->fetchOne($matchSql);
        }

        return (int) $this->connection->executeStatement($updateSql);
    }
}
