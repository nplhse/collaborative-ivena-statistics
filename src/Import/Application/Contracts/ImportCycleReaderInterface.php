<?php

declare(strict_types=1);

namespace App\Import\Application\Contracts;

/**
 * Upload times of the allocation imports that each participating hospital completed (#770).
 */
interface ImportCycleReaderInterface
{
    /**
     * Upload times (`import.created_at`) of completed or partial allocation imports since $since, oldest first, per
     * participating hospital. Hospitals without such an import are missing.
     *
     * @return array<int, non-empty-list<\DateTimeImmutable>> hospital id => upload times
     */
    public function completedAllocationImports(\DateTimeImmutable $since): array;
}
