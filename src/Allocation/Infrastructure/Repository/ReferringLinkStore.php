<?php

declare(strict_types=1);

namespace App\Allocation\Infrastructure\Repository;

use App\Allocation\Application\Contracts\ReferringLinkStoreInterface;
use Doctrine\DBAL\Connection;

/**
 * @psalm-suppress UnusedClass Wired via ReferringLinkStoreInterface autowiring.
 */
final readonly class ReferringLinkStore implements ReferringLinkStoreInterface
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    #[\Override]
    public function linkBatch(int $afterId, int $limit, ?int $termId = null): array
    {
        /** @var list<array{id: int|string, term_id: int|string, term: string, decision: string|null, decided_hospital_id: int|string|null, place: string|null, receiving_hospital_id: int|string, resolved_hospital_id: int|string|null, resolved_by: string|null}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            <<<'SQL'
SELECT l.id, t.id AS term_id, t.term, t.decision, t.hospital_id AS decided_hospital_id, t.place,
       a.hospital_id AS receiving_hospital_id, l.resolved_hospital_id, l.resolved_by
FROM allocation_referring_term l
JOIN referring_term t ON t.id = l.referring_term_id
JOIN allocation a ON a.id = l.allocation_id
WHERE l.id > :after
  AND (CAST(:term AS int) IS NULL OR l.referring_term_id = :term)
ORDER BY l.id
LIMIT :limit
SQL,
            ['after' => $afterId, 'limit' => $limit, 'term' => $termId],
        );

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'term_id' => (int) $row['term_id'],
            'term' => $row['term'],
            'decision' => $row['decision'],
            'decided_hospital_id' => null === $row['decided_hospital_id'] ? null : (int) $row['decided_hospital_id'],
            'place' => $row['place'],
            'receiving_hospital_id' => (int) $row['receiving_hospital_id'],
            'resolved_hospital_id' => null === $row['resolved_hospital_id'] ? null : (int) $row['resolved_hospital_id'],
            'resolved_by' => $row['resolved_by'],
        ], $rows);
    }

    #[\Override]
    public function updateResolutions(array $resolutions): void
    {
        foreach (array_chunk($resolutions, 1000) as $chunk) {
            $values = [];
            $params = [];
            foreach ($chunk as $resolution) {
                $values[] = '(CAST(? AS int), CAST(? AS int), CAST(? AS varchar))';
                $params[] = $resolution['id'];
                $params[] = $resolution['resolved_hospital_id'];
                $params[] = $resolution['resolved_by'];
            }

            $this->connection->executeStatement(
                'UPDATE allocation_referring_term l SET resolved_hospital_id = v.hospital_id, resolved_by = v.resolved_by '
                .'FROM (VALUES '.implode(', ', $values).') AS v(id, hospital_id, resolved_by) WHERE l.id = v.id',
                $params,
            );
        }
    }

    #[\Override]
    public function deleteLinksOfTerm(int $termId): void
    {
        $this->connection->executeStatement('DELETE FROM allocation_referring_term WHERE referring_term_id = :term', ['term' => $termId]);
    }
}
