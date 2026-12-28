<?php

declare(strict_types=1);

namespace App\Statistics\ClosureAnalytics\Application\Timeline;

use App\Statistics\Application\DTO\StatisticsPeriodBounds;

/**
 * The months of the selected period with their closure time and number of events.
 */
final readonly class ClosureTimelineMonthTable
{
    /**
     * @param array<int, array<int, ClosureTimelineMonth>> $years      year => month number => month
     * @param array<int, ClosureTimelineTotal>             $yearTotals
     */
    private function __construct(
        public array $years,
        public array $yearTotals,
    ) {
    }

    /**
     * A period without an end runs to the current month, or to the last month with a closure when that is later.
     *
     * @param array<string, ClosureTimelineTotal> $months     months with closures, key Y-m, in chronological order
     * @param array<int, ClosureTimelineTotal>    $yearTotals
     */
    public static function create(array $months, array $yearTotals, StatisticsPeriodBounds $bounds, \DateTimeImmutable $now): self
    {
        if ([] === $months) {
            return new self([], []);
        }

        $timezone = $now->getTimezone();
        $first = $bounds->from?->format('Y-m') ?? array_key_first($months);
        $last = $bounds->toExclusive?->modify('-1 second')->format('Y-m') ?? max(array_key_last($months), $now->format('Y-m'));
        $years = [];
        for ($month = new \DateTimeImmutable($first.'-01', $timezone); $month->format('Y-m') <= $last; $month = $month->modify('+1 month')) {
            $years[(int) $month->format('Y')][(int) $month->format('n')] = new ClosureTimelineMonth(
                $month,
                $months[$month->format('Y-m')] ?? new ClosureTimelineTotal(),
                $month->format('Y-m') === $now->format('Y-m'),
            );
        }

        return new self($years, $yearTotals);
    }

    public function hasRunningMonth(): bool
    {
        return array_any($this->years, static fn (array $months): bool => array_any($months, static fn (ClosureTimelineMonth $month): bool => $month->running));
    }
}
