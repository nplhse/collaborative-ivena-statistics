<?php

declare(strict_types=1);

namespace App\Statistics\Application\Projection;

/**
 * How AllocationProjectionDeduplicator groups allocations into duplicates.
 */
enum DeduplicationStrategy: string
{
    /** Same hospital, ENR hash and event fingerprint; only rows with a case_id_hash. */
    case Enr = 'enr';

    /** Same event fingerprint; only rows without a case_id_hash. */
    case Fingerprint = 'fingerprint';
}
