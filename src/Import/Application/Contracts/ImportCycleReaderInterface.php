<?php

declare(strict_types=1);

namespace App\Import\Application\Contracts;

use App\Allocation\Domain\Enum\SubmissionRhythm;

/**
 * Upload times of the allocation imports that each participating hospital completed (#770), and the submission
 * rhythm a participating hospital chose (#2101, ADR 051).
 */
interface ImportCycleReaderInterface
{
    /**
     * Upload times (`import.created_at`) of completed or partial allocation imports since $since and, with $until, before
     * $until, oldest first, per participating hospital. Hospitals without such an import are missing.
     *
     * @return array<int, non-empty-list<\DateTimeImmutable>> hospital id => upload times
     */
    public function completedAllocationImports(\DateTimeImmutable $since, ?\DateTimeImmutable $until = null): array;

    /**
     * Participating hospitals with a chosen submission rhythm and the upload time of their last completed or partial
     * allocation import, without a time window (a yearly hospital is late only after 545 days); null without one. With
     * $until, only imports before $until count. The rhythm has no history: it is today's choice (#2656).
     *
     * @return array<int, array{rhythm: SubmissionRhythm, lastImport: \DateTimeImmutable|null}> hospital id => rhythm
     */
    public function chosenRhythms(?\DateTimeImmutable $until = null): array;
}
