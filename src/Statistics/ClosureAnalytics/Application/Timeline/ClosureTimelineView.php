<?php

declare(strict_types=1);

namespace App\Statistics\ClosureAnalytics\Application\Timeline;

use App\Statistics\Application\DTO\StatisticsFilterPeriod;
use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeClock;

/**
 * The view of the closure timeline a link asks for, limited to the selected period.
 */
final readonly class ClosureTimelineView
{
    private const int HOURS_PER_CELL = 2;

    /**
     * @param \DateTimeImmutable|null              $date a day inside the view; the views above it are the ones that contain this day
     * @param non-empty-list<ClosureTimelineLevel> $path the views from the start to this one
     */
    private function __construct(
        public ClosureTimelineLevel $level,
        public ?\DateTimeImmutable $date,
        public StatisticsPeriodBounds $bounds,
        public array $path,
    ) {
    }

    /**
     * A view the period does not offer, and a date outside the period, lead to the start of the period.
     */
    public static function create(
        StatisticsFilterPeriod $period,
        StatisticsPeriodBounds $bounds,
        ?ClosureTimelineLevel $level,
        ?\DateTimeImmutable $date,
    ): self {
        $bounds = new StatisticsPeriodBounds(self::wall($bounds->from), self::wall($bounds->toExclusive));
        $levels = ClosureTimelineLevel::forPeriod($period);

        if ($level instanceof ClosureTimelineLevel && ClosureTimelineLevel::Months !== $level && $date instanceof \DateTimeImmutable) {
            $window = $bounds->intersect($level->start($date), $level->end($date));
            $index = array_search($level, $levels, true);
            if (false !== $index && $window->from < $window->toExclusive) {
                return new self($level, max($date, $window->from), $window, [...\array_slice($levels, 0, $index), $level]);
            }
        }

        return new self($levels[0], ClosureTimelineLevel::Months === $levels[0] ? null : $bounds->from, $bounds, [$levels[0]]);
    }

    /**
     * Header rows of the time axis, from coarse to fine. The month table has none.
     *
     * @return list<list<ClosureTimelineHeaderCell>>
     */
    public function headers(): array
    {
        $from = $this->bounds->from;
        $to = $this->bounds->toExclusive;
        if (!$from instanceof \DateTimeImmutable || !$to instanceof \DateTimeImmutable) {
            return [];
        }

        $levels = match ($this->level) {
            ClosureTimelineLevel::Months => [],
            ClosureTimelineLevel::Year => [ClosureTimelineLevel::Quarter, ClosureTimelineLevel::Month],
            ClosureTimelineLevel::Quarter => [ClosureTimelineLevel::Month, ClosureTimelineLevel::Week],
            ClosureTimelineLevel::Month => [ClosureTimelineLevel::Week, ClosureTimelineLevel::Day],
            ClosureTimelineLevel::Week => [ClosureTimelineLevel::Day],
            ClosureTimelineLevel::Day => [null],
        };

        return array_map(static fn (?ClosureTimelineLevel $level): array => self::cells($level, $from, $to), $levels);
    }

    /**
     * @param ClosureTimelineLevel|null $level null for hours
     *
     * @return list<ClosureTimelineHeaderCell>
     */
    private static function cells(?ClosureTimelineLevel $level, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $duration = $to->getTimestamp() - $from->getTimestamp();
        $cells = [];
        for ($start = $from; $start < $to; $start = $end) {
            // Clock hours counted from midnight, so the later cells keep their label on the days the clocks change.
            $end = min($level?->end($start) ?? $from->setTime(self::HOURS_PER_CELL * (\count($cells) + 1), 0), $to);
            $cells[] = new ClosureTimelineHeaderCell(
                $level,
                $start,
                100 * ($start->getTimestamp() - $from->getTimestamp()) / $duration,
                100 * ($end->getTimestamp() - $start->getTimestamp()) / $duration,
            );
        }

        return $cells;
    }

    private static function wall(?\DateTimeImmutable $date): ?\DateTimeImmutable
    {
        return $date instanceof \DateTimeImmutable ? ClosureVolumeClock::wall($date) : null;
    }
}
