<?php

declare(strict_types=1);

namespace App\Allocation\Application\DTO;

/**
 * An allocation in the sample table of the review tools. It never holds free text.
 */
final readonly class SampleAllocation
{
    public function __construct(
        public string $publicId,
        public \DateTimeImmutable $createdAt,
        public ?string $hospitalName,
        public ?int $indicationCode,
        public ?string $indicationName,
        public ?int $secondaryIndicationCode,
        public ?string $secondaryIndicationName,
        public ?string $departmentName,
        public ?string $gender,
        public ?int $age,
        public ?int $urgency,
    ) {
    }
}
