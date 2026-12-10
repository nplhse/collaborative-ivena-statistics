<?php

declare(strict_types=1);

namespace App\Allocation\Application\HospitalDataRemoval;

use Symfony\Component\Messenger\Attribute\AsMessage;

/**
 * Removes the data of a hospital in the background (#1539, ADR 052 section 9). Sent once the removal was requested;
 * a retry or a repeated message is harmless.
 */
#[AsMessage('async_priority_low')]
final readonly class RemoveHospitalDataMessage
{
    public function __construct(
        public int $hospitalId,
        public int $runId,
        public ?int $requestedByUserId,
    ) {
    }
}
