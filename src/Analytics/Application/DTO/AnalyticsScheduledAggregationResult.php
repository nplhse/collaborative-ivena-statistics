<?php

declare(strict_types=1);

namespace App\Analytics\Application\DTO;

final readonly class AnalyticsScheduledAggregationResult
{
    /**
     * @param list<string> $dates
     * @param list<string> $monthsCounted the months whose distinct users were counted (`Y-m`, #2695)
     */
    public function __construct(
        public array $dates,
        public int $daysProcessed,
        public int $totalRawRequests,
        public int $totalAggregateRows,
        public int $rawRowsDeleted,
        public array $monthsCounted = [],
    ) {
    }
}
