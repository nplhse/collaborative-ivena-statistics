<?php

declare(strict_types=1);

namespace App\Allocation\Infrastructure\Query;

use Doctrine\DBAL\Connection;

/**
 * The imports that have at least one allocation, for rebuilds of the allocation statistics projection
 * (ADR 009, #1984).
 */
final readonly class AllocationImportIdsQuery
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * @return list<int> each import once, ascending
     */
    public function importIdsWithAllocations(): array
    {
        /** @var list<int|string> $rows */
        $rows = $this->connection->fetchFirstColumn('SELECT DISTINCT import_id FROM allocation ORDER BY import_id ASC');

        return array_map(static fn (int|string $value): int => (int) $value, $rows);
    }
}
