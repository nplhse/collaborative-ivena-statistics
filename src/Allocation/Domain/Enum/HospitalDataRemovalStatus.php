<?php

declare(strict_types=1);

namespace App\Allocation\Domain\Enum;

/**
 * State of a removal of a hospital's data (#1539) and of each of its steps.
 */
enum HospitalDataRemovalStatus: string
{
    /** Queued; no step has started. */
    case Pending = 'pending';
    /** A step is running. */
    case Running = 'running';
    /** A step waits for a running import; the job retries later. */
    case Waiting = 'waiting';
    case Completed = 'completed';
    case Failed = 'failed';

    public function isFinal(): bool
    {
        return self::Completed === $this || self::Failed === $this;
    }
}
