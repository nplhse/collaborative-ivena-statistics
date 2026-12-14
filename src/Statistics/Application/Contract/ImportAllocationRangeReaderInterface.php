<?php

declare(strict_types=1);

namespace App\Statistics\Application\Contract;

use App\Statistics\Application\DTO\ImportAllocationRange;

interface ImportAllocationRangeReaderInterface
{
    /**
     * Null when the import does not exist or has no hospital.
     */
    public function forImport(int $importId): ?ImportAllocationRange;
}
