<?php

declare(strict_types=1);

namespace App\Statistics\ClosureAnalytics\Application\Timeline;

use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\ClosureAnalytics\Application\DTO\ClosureTimelineSegment;

/**
 * One line of the timeline: a department of a hospital with one urgency.
 */
final readonly class ClosureTimelineLane
{
    /**
     * @param list<ClosureTimelineBar> $bars
     */
    private function __construct(
        public string $hospitalName,
        public string $departmentName,
        public string $careLevel,
        public array $bars,
    ) {
    }

    /**
     * Intervals of the same event that touch or overlap form one bar.
     *
     * @param list<ClosureTimelineSegment> $segments ordered by start
     *
     * @return list<self> in the order of the segments
     */
    public static function fromSegments(array $segments, StatisticsPeriodBounds $bounds): array
    {
        if (!$bounds->from instanceof \DateTimeImmutable || !$bounds->toExclusive instanceof \DateTimeImmutable) {
            return [];
        }

        /** @var array<string, list<array{segment: ClosureTimelineSegment, endsAt: \DateTimeImmutable}>> $merged */
        $merged = [];
        foreach ($segments as $segment) {
            $key = implode('|', [$segment->hospitalId, $segment->departmentName, $segment->careLevel]);
            $last = array_key_last($merged[$key] ?? []);
            if (null !== $last && $merged[$key][$last]['segment']->eventKey === $segment->eventKey && $segment->startsAt <= $merged[$key][$last]['endsAt']) {
                $merged[$key][$last]['endsAt'] = max($merged[$key][$last]['endsAt'], $segment->endsAt);
                continue;
            }
            $merged[$key][] = ['segment' => $segment, 'endsAt' => $segment->endsAt];
        }

        $from = $bounds->from->getTimestamp();
        $to = $bounds->toExclusive->getTimestamp();

        return array_map(
            static fn (array $bars): self => new self(
                $bars[0]['segment']->hospitalName,
                $bars[0]['segment']->departmentName,
                $bars[0]['segment']->careLevel,
                array_map(static function (array $bar) use ($from, $to): ClosureTimelineBar {
                    $start = max($from, $bar['segment']->startsAt->getTimestamp());
                    $end = min($to, $bar['endsAt']->getTimestamp());

                    return new ClosureTimelineBar(
                        $bar['segment'],
                        $bar['endsAt'],
                        100 * ($start - $from) / ($to - $from),
                        100 * ($end - $start) / ($to - $from),
                    );
                }, $bars),
            ),
            array_values($merged),
        );
    }
}
