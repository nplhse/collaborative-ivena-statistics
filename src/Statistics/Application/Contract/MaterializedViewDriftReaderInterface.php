<?php

declare(strict_types=1);

namespace App\Statistics\Application\Contract;

interface MaterializedViewDriftReaderInterface
{
    /**
     * True when the materialized view no longer holds what its own definition gives, or has no definition.
     */
    public function hasDrifted(string $view): bool;
}
