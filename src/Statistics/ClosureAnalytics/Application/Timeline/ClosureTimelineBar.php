<?php

declare(strict_types=1);

namespace App\Statistics\ClosureAnalytics\Application\Timeline;

use App\Statistics\ClosureAnalytics\Application\DTO\ClosureTimelineSegment;

/**
 * One closure of a department on the time axis. `left` and `width` are percentages of the view.
 */
final readonly class ClosureTimelineBar
{
    public function __construct(
        public ClosureTimelineSegment $segment,
        public \DateTimeImmutable $endsAt,
        public float $left,
        public float $width,
    ) {
    }
}
