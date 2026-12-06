<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Application\Matching;

/**
 * Report of one restore of carried-over match decisions (ADR 050): decisions written for the new allocations,
 * decisions dropped (key not found among the allocations, encounter gone, a side linked elsewhere, or a newer
 * decision on the pair) and decisions whose key or partner was ambiguous; the same for match validation items
 * (dropped: key not found, sample or visit gone, or the position taken).
 */
final readonly class CarryOverResult
{
    public function __construct(
        public int $restored,
        public int $dropped,
        public int $ambiguous,
        public int $validationRestored = 0,
        public int $validationDropped = 0,
        public int $validationAmbiguous = 0,
    ) {
    }
}
