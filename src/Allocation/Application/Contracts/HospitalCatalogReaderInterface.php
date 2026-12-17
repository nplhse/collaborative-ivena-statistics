<?php

declare(strict_types=1);

namespace App\Allocation\Application\Contracts;

use App\Allocation\Application\FreeText\Referring\HospitalCatalog;

/**
 * Reads all catalog hospitals for the referring hospital strategies (ADR 054, section 7).
 */
interface HospitalCatalogReaderInterface
{
    public function catalog(): HospitalCatalog;
}
