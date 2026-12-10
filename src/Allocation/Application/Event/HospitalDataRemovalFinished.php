<?php

declare(strict_types=1);

namespace App\Allocation\Application\Event;

/**
 * The removal of a hospital's data finished or failed (#1539); dispatched after the run was closed, so the person who
 * started it can be told.
 */
final readonly class HospitalDataRemovalFinished
{
    public function __construct(
        public int $runId,
        public int $hospitalId,
        public ?int $requestedByUserId,
        public bool $succeeded,
    ) {
    }
}
