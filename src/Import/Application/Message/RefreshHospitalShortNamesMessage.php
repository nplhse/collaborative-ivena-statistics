<?php

declare(strict_types=1);

namespace App\Import\Application\Message;

/**
 * Sent after an allocation or closure run found IVENA short names that belong to no hospital (#2647): stores new names unassigned
 * and refreshes where the hospital's stored files show its names.
 */
final readonly class RefreshHospitalShortNamesMessage
{
    public function __construct(public int $hospitalId)
    {
    }
}
