<?php

declare(strict_types=1);

namespace App\Statistics\Infrastructure\Query;

use App\Statistics\Application\Contract\AllocationDuplicateWriterInterface;
use Doctrine\DBAL\Connection;

final readonly class AllocationDuplicateWriter implements AllocationDuplicateWriterInterface
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    #[\Override]
    public function transactional(\Closure $operation): mixed
    {
        $this->connection->beginTransaction();

        try {
            $result = $operation();
            $this->connection->commit();
        } catch (\Throwable $e) {
            $this->connection->rollBack();

            throw $e;
        }

        return $result;
    }

    #[\Override]
    public function deleteProjectionRows(array $allocationIds): int
    {
        return $this->deleteByIds('allocation_stats_projection', $allocationIds);
    }

    #[\Override]
    public function deleteAllocations(array $allocationIds): int
    {
        return $this->deleteByIds('allocation', $allocationIds);
    }

    #[\Override]
    public function deleteAssessments(array $assessmentIds): int
    {
        return $this->deleteByIds('assessment', $assessmentIds);
    }

    #[\Override]
    public function deleteOrphanProjections(): int
    {
        return (int) $this->connection->executeStatement(
            <<<'SQL'
DELETE FROM allocation_stats_projection p
WHERE NOT EXISTS (
    SELECT 1 FROM allocation a WHERE a.id = p.id
)
SQL
        );
    }

    /**
     * @param list<int> $ids
     */
    private function deleteByIds(string $table, array $ids): int
    {
        if ([] === $ids) {
            return 0;
        }

        $placeholders = implode(', ', array_fill(0, \count($ids), '?'));

        return (int) $this->connection->executeStatement(
            sprintf('DELETE FROM %s WHERE id IN (%s)', $table, $placeholders),
            $ids,
        );
    }
}
