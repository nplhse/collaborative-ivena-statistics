<?php

declare(strict_types=1);

namespace App\Statistics\ClosureAnalytics\Application\Timeline;

/**
 * One cell of the time axis. `left` and `width` are percentages of the view.
 */
final readonly class ClosureTimelineHeaderCell
{
    /**
     * @param ClosureTimelineLevel|null $level the view the cell opens, null for hours
     */
    public function __construct(
        public ?ClosureTimelineLevel $level,
        public \DateTimeImmutable $startsAt,
        public float $left,
        public float $width,
    ) {
    }
}
