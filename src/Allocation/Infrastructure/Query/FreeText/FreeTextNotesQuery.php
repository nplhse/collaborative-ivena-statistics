<?php

declare(strict_types=1);

namespace App\Allocation\Infrastructure\Query\FreeText;

use App\Allocation\Application\Contracts\FreeTextNotesReaderInterface;
use Doctrine\DBAL\Connection;

/**
 * Filled `allocation.notes` in batches by id (ADR 054), so that the whole table is never held in memory.
 *
 * @psalm-suppress UnusedClass Wired via FreeTextNotesReaderInterface autowiring.
 */
final readonly class FreeTextNotesQuery implements FreeTextNotesReaderInterface
{
    public const int BATCH_SIZE = 5000;

    public function __construct(
        private Connection $connection,
        private int $batchSize = self::BATCH_SIZE,
    ) {
    }

    #[\Override]
    public function filledNotes(): iterable
    {
        $afterId = 0;

        do {
            /** @var list<array{id: int|string, notes: string}> $rows */
            $rows = $this->connection->fetchAllAssociative(
                <<<'SQL'
SELECT a.id, a.notes
FROM allocation a
WHERE a.id > :after AND a.notes !~ '^\s*$'
ORDER BY a.id
LIMIT :limit
SQL,
                ['after' => $afterId, 'limit' => $this->batchSize],
            );

            foreach ($rows as $row) {
                $afterId = (int) $row['id'];
                yield $row['notes'];
            }
        } while (\count($rows) === $this->batchSize);
    }
}
