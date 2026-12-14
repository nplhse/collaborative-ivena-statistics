<?php

declare(strict_types=1);

namespace App\Import\Application\Contracts;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Lets another context keep what it needs before a run replaces the data of an earlier run or attempt of
 * the same import (reprocess, requeue, redelivery, resume of a failed run), for example the match decisions
 * of the import's allocations (ADR 050).
 *
 * Called by ImportPreviousRunCleanupService before the data removers (ImportDataRemoverInterface), in the
 * same transaction: the import's rows still exist, and a participant that throws rolls the removal back.
 * Never called when an import is deleted. The context that keeps the data implements this, so Import does
 * not depend on it; what it keeps and how it restores it is its own business.
 *
 * The deduplication after an allocation import (ImportAllocationDeduplicationService) calls
 * beforeDuplicatesRemoved() in its transaction, before it deletes duplicate allocations, also those of other imports
 * (E6 of ADR 050).
 */
#[AutoconfigureTag(self::TAG)]
interface ImportRerunParticipantInterface
{
    public const string TAG = 'import.rerun_participant';

    public function beforeRerun(int $importId): void;

    /**
     * The deduplication after a run of $importId is about to delete these allocations (duplicates of rows it keeps,
     * mostly of older imports), in its transaction.
     *
     * @param non-empty-list<int> $allocationIds
     */
    public function beforeDuplicatesRemoved(int $importId, array $allocationIds): void;
}
