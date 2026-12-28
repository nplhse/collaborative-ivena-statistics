<?php

declare(strict_types=1);

namespace App\Allocation\Infrastructure\Repository;

use App\Allocation\Application\Contracts\ReferringTermRegistryInterface;
use App\Allocation\Application\FreeText\Referring\ReferringTermState;
use App\Allocation\Domain\Enum\ReferringTermDecision;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;

/**
 * Creates referring term rows with an insert that ignores conflicts and remembers the state of every term it met, so
 * a run asks the database once per term.
 */
final class ReferringTermRegistry implements ReferringTermRegistryInterface
{
    /** @var array<string, ReferringTermState> */
    private array $states = [];

    private int $created = 0;

    public function __construct(
        private readonly Connection $connection,
        private readonly ClockInterface $clock,
    ) {
    }

    #[\Override]
    public function reset(): void
    {
        $this->states = [];
        $this->created = 0;
    }

    #[\Override]
    public function stateFor(string $term): ReferringTermState
    {
        if (isset($this->states[$term])) {
            return $this->states[$term];
        }

        $inserted = $this->connection->fetchOne(
            'INSERT INTO referring_term (term, created_at) VALUES (:term, :created_at) ON CONFLICT DO NOTHING RETURNING id',
            ['term' => $term, 'created_at' => $this->clock->now()->format('Y-m-d H:i:s')],
        );

        if (false !== $inserted) {
            ++$this->created;

            return $this->states[$term] = new ReferringTermState((int) $inserted, $term);
        }

        /** @var array{id: int|string, decision: string|null, hospital_id: int|string|null, place: string|null}|false $row */
        $row = $this->connection->fetchAssociative(
            'SELECT id, decision, hospital_id, place FROM referring_term WHERE term = :term',
            ['term' => $term],
        );

        if (false === $row) {
            throw new \RuntimeException('A referring term row was neither created nor found.');
        }

        return $this->states[$term] = new ReferringTermState(
            (int) $row['id'],
            $term,
            null === $row['decision'] ? null : ReferringTermDecision::from($row['decision']),
            null === $row['hospital_id'] ? null : (int) $row['hospital_id'],
            $row['place'],
        );
    }

    #[\Override]
    public function deleteUnusedOpenTerms(): int
    {
        return (int) $this->connection->executeStatement(
            <<<'SQL'
DELETE FROM referring_term t
WHERE t.decision IS NULL
  AND t.created_at < :created_before
  AND NOT EXISTS (SELECT 1 FROM allocation_referring_term l WHERE l.referring_term_id = t.id)
SQL,
            ['created_before' => $this->clock->now()->modify('-1 day')->format('Y-m-d H:i:s')],
        );
    }

    #[\Override]
    public function createdCount(): int
    {
        return $this->created;
    }
}
