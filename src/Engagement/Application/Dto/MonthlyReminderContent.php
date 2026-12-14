<?php

declare(strict_types=1);

namespace App\Engagement\Application\Dto;

final readonly class MonthlyReminderContent
{
    /**
     * @param list<MonthlyReminderChartBar>                              $chartBars
     * @param list<MonthlyReminderSegment>                               $urgencySegments
     * @param list<MonthlyReminderSegment>                               $genderSegments
     * @param list<\App\Statistics\Application\Insights\HospitalInsight> $insights
     * @param array<string, string>                                      $submissionPeriods period key => success|failed|missing
     * @param array<string, string>                                      $submissionLabels  period key => tile label
     */
    public function __construct(
        public string $hospitalName,
        /** `month`, `quarter` or `year` (#2101): selects the wording of the texts. */
        public string $periodUnit,
        public string $reportingPeriodLabel,
        public int $reportingYear,
        public string $uploadPeriodLabel,
        public string $preheader,
        public bool $isPersonalized,
        public int $allocationCount,
        public ?float $allocationMomPercent,
        public string $lastImportLabel,
        public bool $lastImportStale,
        /** Null without allocations in the period (#1788). */
        public ?float $withPhysicianPercent,
        public ?float $withPhysicianBaselineDeltaPp,
        public ?string $baselinePeriodLabel,
        /** Null without a valid transport time in the period (#1788). */
        public ?float $meanTransportMinutes,
        public ?float $meanTransportBaselineDeltaMinutes,
        public string $trendSummary,
        public array $chartBars,
        public array $urgencySegments,
        public ?string $urgencyBenchmarkNote,
        public array $genderSegments,
        public array $insights,
        public int $submissionPeriodsCompleted,
        public int $submissionPeriodsTotal,
        public int $submissionProgressPercent,
        public array $submissionPeriods,
        public array $submissionLabels,
        public ?string $longestSubmissionGapLabel,
        public string $importCreateUrl,
        public string $statisticsDashboardUrl,
        public string $benchmarkingUrl,
        /** Monthly report for a month, otherwise the statistics of the quarter or year. */
        public string $reportUrl,
        public int $closedDepartmentCount = 0,
        public ?float $closedDepartmentSharePercent = null,
        public ?float $closedDepartmentMomPercent = null,
        public ?int $platformAllocationCount = null,
        public ?float $platformAllocationMomPercent = null,
        public ?int $platformActiveHospitals = null,
        public ?int $platformImports = null,
    ) {
    }
}
