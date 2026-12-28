<?php

declare(strict_types=1);

namespace App\Allocation\Application\FreeText\Referring;

use App\Allocation\Domain\Enum\ReferringResolution;

/**
 * The answer of the first strategy that settles a term: a hospital, or none when the strategy settles the term without
 * one (a rejected term, for example). Later strategies are not asked.
 */
final readonly class ReferringStrategyResult
{
    public function __construct(
        public ?int $hospitalId,
        public ReferringResolution $resolvedBy,
    ) {
    }
}
