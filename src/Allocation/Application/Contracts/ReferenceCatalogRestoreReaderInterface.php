<?php

declare(strict_types=1);

namespace App\Allocation\Application\Contracts;

/**
 * Reads what a catalog restore needs from the current catalog (ADR 020, ADR 009).
 */
interface ReferenceCatalogRestoreReaderInterface
{
    /**
     * Rows the restore would delete, per type; aliases as "<type>-alias".
     *
     * @return array<string, int>
     */
    public function currentCounts(): array;

    /**
     * @return array<string, string> AGS of each district with a dispatch area → public id of that dispatch area
     */
    public function districtAssignments(): array;
}
