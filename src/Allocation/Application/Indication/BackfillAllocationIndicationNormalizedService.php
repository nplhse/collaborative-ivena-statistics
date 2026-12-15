<?php

declare(strict_types=1);

namespace App\Allocation\Application\Indication;

use Doctrine\DBAL\Connection;

/**
 * Copies normalized indication IDs from indication_raw onto allocation rows and keeps raw.normalized in sync with raw.target.
 */
final readonly class BackfillAllocationIndicationNormalizedService
{
    /** @psalm-suppress PossiblyUnusedMethod */
    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * The imports whose projection rows a rebuild after the backfill has to refresh.
     *
     * @return list<int> ascending
     */
    public function importIdsWithAllocations(): array
    {
        /** @var list<int|string> $rows */
        $rows = $this->connection->fetchFirstColumn('SELECT DISTINCT import_id FROM allocation ORDER BY import_id ASC');

        return array_map(static fn (int|string $value): int => (int) $value, $rows);
    }

    public function run(bool $dryRun = false, bool $syncRawNormalizedFromTarget = true, bool $backfillAllocations = true): BackfillAllocationIndicationNormalizedResult
    {
        $rawSynced = 0;
        $primaryUpdated = 0;
        $secondaryUpdated = 0;

        if ($syncRawNormalizedFromTarget) {
            $rawSynced = $this->countOrUpdateRawNormalizedFromTarget($dryRun);
        }

        if ($backfillAllocations) {
            $primaryUpdated = $this->countOrUpdateAllocationPrimary($dryRun);
            $secondaryUpdated = $this->countOrUpdateAllocationSecondary($dryRun);
        }

        return new BackfillAllocationIndicationNormalizedResult(
            $rawSynced,
            $primaryUpdated,
            $secondaryUpdated,
        );
    }

    public function runForIndicationRawId(int $indicationRawId): BackfillAllocationIndicationNormalizedResult
    {
        $this->syncRawNormalizedFromTargetForRawId($indicationRawId);
        $primaryUpdated = $this->updateAllocationPrimaryForRawId($indicationRawId);
        $secondaryUpdated = $this->updateAllocationSecondaryForRawId($indicationRawId);
        $projectionUpdated = $this->updateProjectionForRawId($indicationRawId);

        return new BackfillAllocationIndicationNormalizedResult(
            1,
            $primaryUpdated,
            $secondaryUpdated,
            $projectionUpdated,
        );
    }

    private function syncRawNormalizedFromTargetForRawId(int $indicationRawId): void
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

    private function updateAllocationPrimaryForRawId(int $indicationRawId): int
    {
        return (int) $this->connection->executeStatement(
            <<<'SQL'
UPDATE allocation a
SET indication_normalized_id = COALESCE(r.normalized_id, r.target_id)
FROM indication_raw r
WHERE r.id = a.indication_raw_id
  AND r.id = :rawId
  AND a.indication_normalized_id IS NULL
  AND COALESCE(r.normalized_id, r.target_id) IS NOT NULL
SQL,
            ['rawId' => $indicationRawId],
        );
    }

    private function updateAllocationSecondaryForRawId(int $indicationRawId): int
    {
        return (int) $this->connection->executeStatement(
            <<<'SQL'
UPDATE allocation a
SET secondary_indication_normalized_id = COALESCE(r.normalized_id, r.target_id)
FROM indication_raw r
WHERE r.id = a.secondary_indication_raw_id
  AND r.id = :rawId
  AND a.secondary_indication_normalized_id IS NULL
  AND COALESCE(r.normalized_id, r.target_id) IS NOT NULL
SQL,
            ['rawId' => $indicationRawId],
        );
    }

    private function updateProjectionForRawId(int $indicationRawId): int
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

    private function countOrUpdateRawNormalizedFromTarget(bool $dryRun): int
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

    private function countOrUpdateAllocationPrimary(bool $dryRun): int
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

    private function countOrUpdateAllocationSecondary(bool $dryRun): int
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
