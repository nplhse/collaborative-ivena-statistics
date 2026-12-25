<?php

declare(strict_types=1);

namespace App\Statistics\ClosureAnalytics\Application\DTO;

/**
 * The closures of the viewer's own hospitals on the statistics overview (#3199).
 */
final readonly class ClosureOverviewSummary
{
    /**
     * @param list<string>   $labels        `YYYY-MM` or `YYYY-MM-DD`
     * @param list<int|null> $closedMinutes null for a point without closure data
     * @param list<string>   $levels        data level of each point
     */
    public function __construct(
        public int $closureCount,
        public int $totalClosedMinutes,
        public array $labels,
        public array $closedMinutes,
        public array $levels,
        /** Months of the axis; null for a series of days. */
        public ?int $monthCount,
        public ?int $monthsWithData,
    ) {
    }

    public function lacksMonths(): bool
    {
        return $this->monthsWithData !== $this->monthCount;
    }
}
