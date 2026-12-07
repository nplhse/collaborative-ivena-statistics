<?php

declare(strict_types=1);

namespace App\Import\Application\Cycle;

use App\Allocation\Domain\Enum\SubmissionRhythm;

/**
 * Upload cycle of one hospital and how far its next allocation import is behind it (#770). With a chosen submission
 * rhythm the deadlines are the rhythm's fixed ones (#2101, ADR 051); otherwise they are derived from the history.
 */
final readonly class ImportCycleAssessment
{
    /**
     * @param SubmissionRhythm|null $chosenRhythm      the rhythm whose deadlines apply; null when they are derived
     * @param int|null              $observedCycleDays median gap of the uploads in the history window; null with too
     *                                                 few uploads for a usual cycle
     */
    public function __construct(
        public int $hospitalId,
        public int $expectedCycleDays,
        public int $delayedAfterDays,
        public int $overdueAfterDays,
        public int $daysSinceLastImport,
        public ?SubmissionRhythm $chosenRhythm = null,
        public ?int $observedCycleDays = null,
    ) {
    }

    public function status(): ImportCycleStatus
    {
        return match (true) {
            $this->daysSinceLastImport > $this->overdueAfterDays => ImportCycleStatus::Late,
            $this->daysSinceLastImport > $this->delayedAfterDays => ImportCycleStatus::Delayed,
            default => ImportCycleStatus::OnTrack,
        };
    }

    public function isOverdue(): bool
    {
        return ImportCycleStatus::Late === $this->status();
    }
}
