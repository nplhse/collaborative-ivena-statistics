<?php

declare(strict_types=1);

namespace App\Statistics\HospitalPopulation\Application\DTO;

/**
 * One cell of an allocation cross table. A cell hidden by the small-cell rule (#2519) has no figures, only its
 * suppression label.
 */
final readonly class AllocationCrossTableCell
{
    public function __construct(
        public ?int $totalAllocations,
        public ?int $hospitalCount,
        public ?float $meanPerHospital,
        public ?float $sharePercent,
        public ?string $suppressionLabel = null,
    ) {
    }
}
