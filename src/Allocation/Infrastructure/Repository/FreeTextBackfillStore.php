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
        /** @var list<array{id: int|string, notes: string, dispatch_area_id: int|string, hospital_id: int|string}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            <<<'SQL'
SELECT a.id, a.notes, a.dispatch_area_id, a.hospital_id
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
            static fn (array $row): array => [
                'id' => (int) $row['id'],
                'notes' => $row['notes'],
                'dispatch_area_id' => (int) $row['dispatch_area_id'],
                'hospital_id' => (int) $row['hospital_id'],
            ],
            $rows,
        );
    }

    #[\Override]
    public function replaceFacts(array $allocations, array $links, int $version, array $referringLinks): void
    {
        if ([] === $allocations) {
            return;
        }

        $ids = '{'.implode(',', array_keys($allocations)).'}';

        $this->connection->transactional(static function (Connection $connection) use ($ids, $allocations, $links, $version, $referringLinks): void {
            $connection->executeStatement(
                'DELETE FROM allocation_vehicle WHERE allocation_id = ANY(CAST(:ids AS int[]))',
                ['ids' => $ids],
            );
            $connection->executeStatement(
                'DELETE FROM allocation_referring_term WHERE allocation_id = ANY(CAST(:ids AS int[]))',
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

            foreach (array_chunk($referringLinks, 1000) as $chunk) {
                $values = [];
                $params = [];
                foreach ($chunk as $link) {
                    $values[] = '(?, ?, ?, ?)';
                    $params[] = $link['allocation_id'];
                    $params[] = $link['referring_term_id'];
                    $params[] = $link['resolved_hospital_id'];
                    $params[] = $link['resolved_by'];
                }
                $connection->executeStatement(
                    'INSERT INTO allocation_referring_term (allocation_id, referring_term_id, resolved_hospital_id, resolved_by) VALUES '.implode(', ', $values),
                    $params,
                );
            }

            foreach (array_chunk($allocations, 1000, true) as $chunk) {
                $values = [];
                $params = [$version];
                foreach ($chunk as $id => $facts) {
                    $values[] = '(CAST(? AS int), CAST(? AS json), CAST(? AS boolean))';
                    $params[] = $id;
                    $params[] = json_encode($facts['pathogens'], \JSON_THROW_ON_ERROR);
                    $params[] = $facts['unknown_pathogen'] ? 'true' : 'false';
                }

                $connection->executeStatement(
                    'UPDATE allocation a SET free_text_extractor_version = ?, free_text_pathogens = v.pathogens, '
                    .'free_text_unknown_pathogen = v.unknown_pathogen FROM (VALUES '.implode(', ', $values).') '
                    .'AS v(id, pathogens, unknown_pathogen) WHERE a.id = v.id',
                    $params,
                );
            }
        });
    }
}
