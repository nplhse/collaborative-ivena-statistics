<?php

declare(strict_types=1);

namespace App\Statistics\ClosureAnalytics\Application\Timeline;

final readonly class ClosureTimelineTotal
{
    /**
     * @param int $eventCount every event counts once, also when it reaches into several months
     */
    public function __construct(
        public int $closedMinutes = 0,
        public int $eventCount = 0,
    ) {
    }
}
