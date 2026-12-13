<?php

declare(strict_types=1);

namespace App\Statistics\HospitalPopulation\Application\DTO;

/**
 * One group of the allocation basis. A group hidden by the small-cell rule (#2519) has no figures, only its
 * suppression label.
 */
final readonly class AllocationGroupStats
{
    public function __construct(
        public string $key,
        public string $label,
        public ?int $totalAllocations,
        public ?float $sharePercent,
        public ?int $hospitalCount,
        public ?float $meanPerHospital,
        public ?float $medianPerHospital,
        public ?string $suppressionLabel = null,
    ) {
    }
}
