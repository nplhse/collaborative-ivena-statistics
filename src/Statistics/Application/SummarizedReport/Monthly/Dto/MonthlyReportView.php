<?php

declare(strict_types=1);

namespace App\Statistics\Application\SummarizedReport\Monthly\Dto;

use App\Statistics\Application\Insights\HospitalInsight;

final readonly class MonthlyReportView
{
    /**
     * @param list<MonthlyReportSegment>             $urgencySegments
     * @param list<MonthlyReportSegment>             $genderSegments
     * @param list<MonthlyReportTopRow>              $topDiagnoses
     * @param list<MonthlyReportTopRow>              $topOccasions
     * @param list<MonthlyReportTopRow>              $topDepartments
     * @param list<HospitalInsight>                  $insights
     * @param list<array{label: string, value: int}> $allocationTrend allocations per month up to the report month, see MonthlyReportBuilder::TREND_MONTHS
     * @param array{
     *     chartType: string,
     *     labels: list<string>,
     *     counts: list<int|null>,
     *     suppressedLabels?: list<string|null>,
     *     valueLabel?: string,
     *     xAxisLabel?: string,
     *     yAxisLabel?: string
     * } $dailyChart
     */
    public function __construct(
        public string $periodLabel,
        public int $year,
        public int $month,
        public bool $hasData,
        public int $allocationCount,
        public ?float $withPhysicianPercent,
        public ?float $withPhysicianMomPercent,
        public ?float $meanTransportMinutes,
        public ?float $meanTransportMomMinutes,
        public ?float $resusPercent,
        public ?float $resusMomPercent,
        public array $urgencySegments,
        public array $genderSegments,
        public array $topDiagnoses,
        public array $topOccasions,
        public array $topDepartments,
        public MonthlyReportClosedDepartmentView $closedDepartment,
        public array $insights,
        public array $dailyChart,
        public string $importCreateUrl,
        public string $dashboardUrl,
        public string $benchmarkingUrl,
        public string $previousMonthLabel,
        public int $previousYear,
        public int $previousMonth,
        public ?string $nextMonthLabel,
        public ?int $nextYear,
        public ?int $nextMonth,
        public bool $nextEnabled,
        public bool $hasSourceData = false,
        public bool $canImport = false,
        public array $allocationTrend = [],
        /** Texts shown instead of hidden figures (#1858). */
        public ?string $allocationCountSuppressionLabel = null,
        public ?string $withPhysicianSuppressionLabel = null,
        public ?string $resusSuppressionLabel = null,
        /** The mean transport time's text when it or the month's count is hidden, and its number of values (#2869). */
        public ?string $meanTransportSuppressionLabel = null,
        public ?int $meanTransportObservations = null,
    ) {
    }
}
