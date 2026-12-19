<?php

declare(strict_types=1);

namespace App\Allocation\Application\Contracts;

use App\Allocation\Application\ReferenceCatalog\Restore\RestoreBlocker;

/**
 * Finds every row outside the catalog that refers to catalog rows and would block a restore (ADR 020, ADR 009).
 */
interface ReferenceCatalogDependencyInspectorInterface
{
    /**
     * @return list<RestoreBlocker>
     */
    public function blockers(): array;
}
