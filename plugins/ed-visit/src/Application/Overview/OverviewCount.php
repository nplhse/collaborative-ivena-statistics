<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Application\Overview;

/**
 * One count of the encounter overview with its share of a stated denominator. The overview shows the figures of the
 * viewer's own hospitals exactly (#2876); a count of 0 has no share.
 */
final readonly class OverviewCount
{
    /** Percent of the denominator, null when the count or the denominator is 0. */
    public ?float $share;

    public function __construct(
        public string $key,
        public int $count,
        int $denominator,
    ) {
        $this->share = $count <= 0 || $denominator <= 0 ? null : $count * 100 / $denominator;
    }
}
