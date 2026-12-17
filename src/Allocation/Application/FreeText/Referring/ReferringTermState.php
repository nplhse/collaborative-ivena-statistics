<?php

declare(strict_types=1);

namespace App\Allocation\Application\FreeText\Referring;

use App\Allocation\Domain\Enum\ReferringTermDecision;

/**
 * A referring hospital term with the decision of the review, as the strategies see it (ADR 054, section 7).
 */
final readonly class ReferringTermState
{
    public function __construct(
        public int $id,
        public string $term,
        public ?ReferringTermDecision $decision = null,
        public ?int $hospitalId = null,
        public ?string $place = null,
    ) {
    }
}
