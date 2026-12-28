<?php

declare(strict_types=1);

namespace App\Allocation\UI\Http\DTO;

use App\Allocation\Domain\Enum\VehicleReviewSegment;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class VehicleReviewWorklistQueryDTO
{
    public function __construct(
        #[Assert\GreaterThan(0)]
        public int $page = 1,

        #[Assert\Range(min: 1, max: 100)]
        public int $limit = 25,

        #[Assert\Choice(choices: ['asc', 'desc'])]
        public string $orderBy = 'desc',

        #[Assert\Choice(choices: ['occurrences', 'callSign', 'regionCode'])]
        public string $sortBy = 'occurrences',

        public ?string $search = null,

        public VehicleReviewSegment $segment = VehicleReviewSegment::Open,
    ) {
    }
}
