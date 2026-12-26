<?php

declare(strict_types=1);

namespace App\Statistics\ClosureAnalytics\Application\Timeline;

final readonly class ClosureTimelineMonth
{
    public function __construct(
        public \DateTimeImmutable $startsAt,
        public ClosureTimelineTotal $total,
        public bool $running,
    ) {
    }
}
