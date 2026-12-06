<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Application\Matching;

/**
 * Report of one restore of carried-over match decisions (ADR 050): decisions written for the new allocations,
 * decisions dropped (key not found among the allocations, encounter gone, a side linked elsewhere, or a newer
 * decision on the pair) and decisions whose key or partner was ambiguous.
 */
final readonly class CarryOverResult
{
    public function __construct(
        public int $restored,
        public int $dropped,
        public int $ambiguous,
    ) {
    }
}
