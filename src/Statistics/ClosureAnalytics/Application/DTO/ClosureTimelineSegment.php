<?php

declare(strict_types=1);

namespace App\Statistics\ClosureAnalytics\Application\DTO;

final readonly class ClosureTimelineSegment
{
    public function __construct(
        public int $hospitalId,
        public string $hospitalName,
        public string $departmentName,
        public string $careLevel,
        public string $eventKey,
        public ClosureEventType $eventType,
        public int $intervalId,
        public \DateTimeImmutable $startsAt,
        public \DateTimeImmutable $endsAt,
    ) {
    }
}
