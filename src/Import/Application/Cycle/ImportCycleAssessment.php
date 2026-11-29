<?php

declare(strict_types=1);

namespace App\Import\Application\Cycle;

/**
 * Upload cycle of one hospital and how far its next allocation import is behind it (#770).
 */
final readonly class ImportCycleAssessment
{
    public function __construct(
        public int $hospitalId,
        public int $expectedCycleDays,
        public int $delayedAfterDays,
        public int $overdueAfterDays,
        public int $daysSinceLastImport,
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
