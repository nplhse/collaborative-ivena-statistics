<?php

declare(strict_types=1);

namespace App\Import\Application\Contracts;

use App\Import\Domain\Entity\Import;

/**
 * Loads imports for application services (ADR 009).
 */
interface ImportLookupInterface
{
    public function findById(int $id): ?Import;

    /**
     * Completed and partial closure imports of a hospital.
     *
     * @return list<Import>
     */
    public function findFinishedClosureImports(int $hospitalId): array;
}
