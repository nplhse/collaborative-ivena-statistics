<?php

declare(strict_types=1);

namespace App\Allocation\Infrastructure\Repository;

use App\Allocation\Application\Contracts\FreeTextBackfillStoreInterface;
use Doctrine\DBAL\Connection;

/**
 * Plain SQL for the free-text backfill (ADR 054): it touches hundreds of thousands of allocations, so it never loads
 * them as entities.
 *
 * @psalm-suppress UnusedClass Wired via FreeTextBackfillStoreInterface autowiring.
 */
final readonly class FreeTextBackfillStore implements FreeTextBackfillStoreInterface
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    #[\Override]
    public function pendingBatch(int $afterId, int $limit, int $version): array
    {
        /** @var list<array{id: int|string, notes: string, dispatch_area_id: int|string}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            <<<'SQL'
SELECT a.id, a.notes, a.dispatch_area_id
FROM allocation a
WHERE a.id > :after
  AND a.notes !~ '^\s*$'
  AND (a.free_text_extractor_version IS NULL OR a.free_text_extractor_version < :version)
ORDER BY a.id
LIMIT :limit
SQL,
            ['after' => $afterId, 'version' => $version, 'limit' => $limit],
        );

        return array_map(
            static fn (array $row): array => ['id' => (int) $row['id'], 'notes' => $row['notes'], 'dispatch_area_id' => (int) $row['dispatch_area_id']],
            $rows,
        );
    }

    #[\Override]
    public function replaceLinks(array $allocationIds, array $links, int $version): void
    {
        if ([] === $allocationIds) {
            return;
        }

        $ids = '{'.implode(',', $allocationIds).'}';

        $this->connection->transactional(static function (Connection $connection) use ($ids, $links, $version): void {
            $connection->executeStatement(
                'DELETE FROM allocation_vehicle WHERE allocation_id = ANY(CAST(:ids AS int[]))',
                ['ids' => $ids],
            );

            foreach (array_chunk($links, 1000) as $chunk) {
                $values = [];
                $params = [];
                foreach ($chunk as $link) {
                    $values[] = '(?, ?, ?, ?)';
                    $params[] = $link['allocation_id'];
                    $params[] = $link['vehicle_id'];
                    $params[] = $link['position'];
                    $params[] = $link['written_prefix'];
                }
                $connection->executeStatement(
                    'INSERT INTO allocation_vehicle (allocation_id, vehicle_id, position, written_prefix) VALUES '.implode(', ', $values),
                    $params,
                );
            }

            $connection->executeStatement(
                'UPDATE allocation SET free_text_extractor_version = :version WHERE id = ANY(CAST(:ids AS int[]))',
                ['version' => $version, 'ids' => $ids],
            );
        });
    }
}
