<?php

declare(strict_types=1);

namespace App\Engagement\Application;

use App\Statistics\Application\DTO\StatisticsContext;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\DTO\StatisticsFilterPeriod;
use App\Statistics\Benchmarking\Application\BenchmarkCriteriaFactory;
use App\Statistics\Benchmarking\Application\BenchmarkReportService;
use App\Statistics\Benchmarking\Application\DTO\BenchmarkReport;

final readonly class MonthlyReminderSelfBenchmarkFactory
{
    public function __construct(
        private MonthlyReminderComparisonFilterFactory $filterFactory,
        private BenchmarkCriteriaFactory $benchmarkCriteriaFactory,
        private BenchmarkReportService $benchmarkReportService,
    ) {
    }

    /**
     * The reporting period (a month, quarter or year, #2101) against the hospital's own last 12 months.
     */
    public function build(StatisticsFilter $reportingFilter): BenchmarkReport
    {
        $hospitalId = (int) $reportingFilter->hospitalId;
        $baselineFilter = $this->filterFactory->createPrimaryFilter(
            $hospitalId,
            StatisticsFilterPeriod::Last12Months,
            null,
            null,
        );

        $context = new StatisticsContext(null, $reportingFilter);

        return $this->benchmarkReportService->build(
            $this->benchmarkCriteriaFactory->create($context, $baselineFilter),
        );
    }
}
