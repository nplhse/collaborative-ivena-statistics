<?php

declare(strict_types=1);

namespace App\Import\Application\Contracts;

use App\Import\Domain\Entity\ImportRun;
use Symfony\Component\Uid\Uuid;

/**
 * Loads import runs for application services (ADR 009).
 */
interface ImportRunLookupInterface
{
    public function findById(Uuid $id): ?ImportRun;
}
