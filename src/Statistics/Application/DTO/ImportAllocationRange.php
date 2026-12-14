<?php

declare(strict_types=1);

namespace App\Statistics\Application\DTO;

/**
 * The hospital of one import and the time range its allocations can cover: the export range of the import,
 * or the first and last projected allocation where the import has no export range.
 */
final readonly class ImportAllocationRange
{
    public function __construct(
        public int $hospitalId,
        public ?\DateTimeImmutable $from,
        public ?\DateTimeImmutable $toExclusive,
    ) {
    }
}
