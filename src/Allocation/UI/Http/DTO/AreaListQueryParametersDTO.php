<?php

declare(strict_types=1);

namespace App\Allocation\UI\Http\DTO;

use App\Shared\Domain\Validation\Constraints\DatabaseIdRange;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class AreaListQueryParametersDTO
{
    public function __construct(
        #[Assert\GreaterThan(0)]
        public int $page = 1,

        #[Assert\Range(min: 1, max: 100)]
        public int $limit = 25,

        #[Assert\Choice(choices: ['asc', 'desc'])]
        public string $orderBy = 'asc',

        #[Assert\Choice(choices: ['id', 'name', 'state', 'lastChange'])]
        public string $sortBy = 'name',

        public ?string $search = null,

        #[DatabaseIdRange]
        public ?int $state = null,
    ) {
    }
}
