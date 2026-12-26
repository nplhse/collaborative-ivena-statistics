<?php

declare(strict_types=1);

namespace App\Statistics\ClosureAnalytics\Application\DTO;

/**
 * The closures of the viewer's own hospitals on the statistics overview (#3199).
 */
final readonly class ClosureOverviewSummary
{
    public function __construct(
        public int $closureCount,
        public int $totalClosedMinutes,
        public ClosureDevelopmentSeries $development,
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
