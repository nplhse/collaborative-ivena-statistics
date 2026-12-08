<?php

declare(strict_types=1);

namespace App\Statistics\Benchmarking\Application\DTO;

use App\Statistics\Application\CellSuppression\CellSuppressionContext;
use App\Statistics\Application\DTO\StatisticsDrawerFilter;
use App\Statistics\Application\DTO\StatisticsFilter;

/**
 * The report of the benchmarking page and what it was built from (#2327).
 */
final readonly class BenchmarkPageReport
{
    public function __construct(
        public StatisticsFilter $comparisonFilter,
        public BenchmarkCriteria $criteria,
        public ?StatisticsDrawerFilter $drawerFilter,
        public CellSuppressionContext $cells,
        public bool $comparisonWithheld,
        public BenchmarkReport $report,
    ) {
    }
}
