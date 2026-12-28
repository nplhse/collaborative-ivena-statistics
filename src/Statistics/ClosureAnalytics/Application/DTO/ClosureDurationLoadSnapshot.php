<?php

declare(strict_types=1);

namespace App\Statistics\ClosureAnalytics\Application\DTO;

final readonly class ClosureDurationLoadSnapshot
{
    /**
     * @param iterable<ClosureDurationInterval> $intervals read once: the query streams them (#2960)
     * @param list<ClosureObservedSegment>      $observed
     */
    public function __construct(
        public iterable $intervals,
        public array $observed,
    ) {
    }
}
