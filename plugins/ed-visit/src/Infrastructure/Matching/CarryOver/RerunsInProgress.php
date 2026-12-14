<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Infrastructure\Matching\CarryOver;

use Symfony\Contracts\Service\ResetInterface;

/**
 * Allocation imports whose rerun cleanup runs in this process right now (ADR 050): the snapshot marks the import
 * before the data removers run, and EncounterMatchDataRemover then queues no matcher run, because the restore after
 * the run queues it. Deleting an import never marks it.
 *
 * Reset between messages and requests, so a mark never outlives the cleanup it was made for.
 */
final class RerunsInProgress implements ResetInterface
{
    /** @var array<int, true> */
    private array $importIds = [];

    public function mark(int $importId): void
    {
        $this->importIds[$importId] = true;
    }

    /**
     * Whether the import is being cleaned up for a rerun; forgets the mark.
     */
    public function consume(int $importId): bool
    {
        $marked = isset($this->importIds[$importId]);
        unset($this->importIds[$importId]);

        return $marked;
    }

    #[\Override]
    public function reset(): void
    {
        $this->importIds = [];
    }
}
