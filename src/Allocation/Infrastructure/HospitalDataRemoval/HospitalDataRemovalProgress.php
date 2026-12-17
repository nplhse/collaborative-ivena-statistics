<?php

declare(strict_types=1);

namespace App\Allocation\Infrastructure\HospitalDataRemoval;

use App\Allocation\Domain\Enum\HospitalDataRemovalStatus;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;

/**
 * Writes the progress of a hospital data removal (#1539) to its run with SQL, step by step, so that the page that
 * follows it sees every finished step at once. SQL instead of the entity manager, because the participants delete
 * with SQL and the job clears the entity manager in between.
 */
final readonly class HospitalDataRemovalProgress
{
    /** @psalm-suppress PossiblyUnusedMethod Wired by the container. */
    public function __construct(
        private Connection $connection,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return array<string, array{status: string, counts?: array<string, int>}> step key => state; empty for an unknown run
     */
    public function steps(int $runId): array
    {
        $steps = $this->connection->fetchOne('SELECT steps FROM hospital_data_removal_run WHERE id = :id', ['id' => $runId]);
        if (!\is_string($steps)) {
            return [];
        }

        /** @var array<string, array{status: string, counts?: array<string, int>}> $decoded */
        $decoded = json_decode($steps, true, flags: \JSON_THROW_ON_ERROR);

        return $decoded;
    }

    /** @return HospitalDataRemovalStatus|null null for an unknown run */
    public function status(int $runId): ?HospitalDataRemovalStatus
    {
        $status = $this->connection->fetchOne('SELECT status FROM hospital_data_removal_run WHERE id = :id', ['id' => $runId]);

        return \is_string($status) ? HospitalDataRemovalStatus::from($status) : null;
    }

    /**
     * @param array<string, int>|null $counts rows removed per item, for a finished step
     */
    public function step(int $runId, string $key, HospitalDataRemovalStatus $status, ?array $counts = null): void
    {
        $state = ['status' => $status->value];
        if (null !== $counts) {
            $state['counts'] = $counts;
        }

        // Read, change and write the whole list: `json` keeps the order of the steps, `jsonb` would sort the keys. Only
        // the job of this run writes it.
        $steps = $this->steps($runId);
        $steps[$key] = $state;
        // A failed step leaves the run running: Messenger may retry the job, and the run fails only when no retry
        // follows (HospitalDataRemovalRetriesExhaustedListener, #2693).
        $runStatus = \in_array($status, [HospitalDataRemovalStatus::Completed, HospitalDataRemovalStatus::Failed], true) ? HospitalDataRemovalStatus::Running : $status;
        $this->connection->executeStatement(
            'UPDATE hospital_data_removal_run SET steps = :steps, status = :status WHERE id = :id',
            ['id' => $runId, 'steps' => json_encode($steps, \JSON_THROW_ON_ERROR), 'status' => $runStatus->value],
        );
    }

    public function finish(int $runId, HospitalDataRemovalStatus $status): void
    {
        $this->connection->executeStatement(
            'UPDATE hospital_data_removal_run SET status = :status, finished_at = :at WHERE id = :id',
            ['id' => $runId, 'status' => $status->value, 'at' => $this->clock->now()->format('Y-m-d H:i:s')],
        );
    }
}
