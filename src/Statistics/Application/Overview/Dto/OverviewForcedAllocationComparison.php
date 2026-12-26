<?php

declare(strict_types=1);

namespace App\Statistics\Application\Overview\Dto;

use App\Statistics\Benchmarking\Application\DTO\BenchmarkMetric;

final readonly class OverviewForcedAllocationComparison
{
    /**
     * @param list<BenchmarkMetric> $metrics
     */
    public function __construct(
        public array $metrics,
        /** False without a previous period (all time) when the comparison rule withholds it or when it lacks data. */
        public bool $hasComparison,
        public bool $suppressRatios,
    ) {
    }
}
