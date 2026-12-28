<?php

declare(strict_types=1);

namespace App\User\Application\Explore;

final readonly class UserHospitalSummary
{
    public function __construct(
        public string $publicId,
        public string $name,
        public string $relation,
        public ?string $dispatchAreaName = null,
        public ?string $stateName = null,
        public ?string $location = null,
        public ?string $tier = null,
        public ?string $size = null,
        public ?int $beds = null,
    ) {
    }
}
