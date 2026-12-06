<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Infrastructure\Matching\CarryOver;

use App\Import\Application\Contracts\ImportRerunParticipantInterface;
use Cois\Plugin\EdVisit\Infrastructure\Query\MatchTriggerQuery;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Before a rerun of an allocation import removes its allocations, keeps their manual match decisions under the
 * allocations' carry-over key (ADR 050, #2108). RestoreMatchDecisionsListener writes them for the new allocations
 * after the next successful run. Deleting an import does not come here: its decisions go as before.
 *
 * Runs in the transaction of the cleanup, before EncounterMatchDataRemover, which then queues no matcher run. The
 * same is done for the allocations the deduplication after a run deletes (E6).
 * Pending carry-overs older than the retention period end here with their decisions counted as dropped.
 *
 * @psalm-suppress UnusedClass Tagged via ImportRerunParticipantInterface.
 */
final readonly class MatchDecisionSnapshot implements ImportRerunParticipantInterface
{
    public function __construct(
        private MatchCarryOverStore $store,
        private MatchTriggerQuery $triggers,
        private RerunsInProgress $reruns,
        private ClockInterface $clock,
        #[Autowire(param: 'app.encounter.matching.carry_over_retention_days')]
        private int $retentionDays,
    ) {
    }

    #[\Override]
    public function beforeRerun(int $importId): void
    {
        // Null for other import types and for hospitals without encounter data: nothing to keep.
        $affected = $this->triggers->allocationImportDays($importId);
        if (null === $affected) {
            return;
        }

        $now = $this->clock->now();
        $this->store->expire($now->modify(sprintf('-%d days', $this->retentionDays)), $now);
        $this->store->keep($importId, $affected['hospitalId'], $affected['days'], $now);
        $this->reruns->mark($importId);
    }

    /**
     * The deduplication after a run of the import deletes these allocations (E6): their decisions and validation
     * items are kept in the import's carry-over and restored for the kept allocation with the same key after the run,
     * like those of a rerun. EncounterMatchDataRemover is not involved, so nothing is marked.
     */
    #[\Override]
    public function beforeDuplicatesRemoved(int $importId, array $allocationIds): void
    {
        $affected = $this->triggers->allocationImportDays($importId);
        if (null === $affected) {
            return;
        }

        $days = $this->triggers->arrivalDaysOf($allocationIds);
        if ([] === $days) {
            return;
        }

        $now = $this->clock->now();
        $this->store->expire($now->modify(sprintf('-%d days', $this->retentionDays)), $now);
        $this->store->keep($importId, $affected['hospitalId'], $days, $now, $allocationIds);
    }
}
