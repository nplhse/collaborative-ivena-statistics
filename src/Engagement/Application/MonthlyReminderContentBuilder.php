<?php

declare(strict_types=1);

namespace App\Engagement\Application;

use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Enum\AllocationUrgency;
use App\Engagement\Application\Dto\MonthlyReminderContent;
use App\Engagement\Application\Dto\ReminderPeriod;
use App\Import\Domain\Entity\Import;
use App\Import\Infrastructure\Repository\ImportRepository;
use App\Kpi\Application\Service\ActiveHospitalCounter;
use App\Kpi\Infrastructure\Repository\KpiDailyRepository;
use App\Shared\Application\Locale\LocaleNumberFormat;
use App\Statistics\Application\ChartBucketMapper;
use App\Statistics\Application\DTO\StatisticsFilterPeriod;
use App\Statistics\Application\DTO\StatisticsFilterScope;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\Statistics\Application\Insights\HospitalInsight;
use App\Statistics\Application\Insights\HospitalInsightSelector;
use App\Statistics\Application\Insights\HospitalInsightTrend;
use App\Statistics\Application\Overview\OverviewPeriodComparisonService;
use App\Statistics\Application\StatisticsPeriodResolver;
use App\Statistics\Application\StatisticsQueryKeys;
use App\Statistics\Benchmarking\Application\DTO\BenchmarkMetricKey;
use App\Statistics\ClosedDepartmentAssignments\Application\ClosedDepartmentShareMath;
use App\Statistics\ClosedDepartmentAssignments\Infrastructure\Query\ClosedDepartmentMetricsQuery;
use App\Statistics\Infrastructure\Query\Overview\GetOverviewDashboardMetricsQuery;
use App\Statistics\Infrastructure\Query\Overview\OverviewQueryCriteria;
use App\Statistics\Infrastructure\Query\ProjectionTimeSeriesQuery;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class MonthlyReminderContentBuilder
{
    private const int MIN_ALLOCATIONS_PERSONALIZED = 20;

    private const int STALE_IMPORT_DAYS = 90;

    private const string TIMEZONE = 'Europe/Berlin';

    /**
     * @param array<string, array{expected_days: int, delayed_after_days: int, overdue_after_days: int}> $rhythmDeadlines
     */
    public function __construct(
        private ReminderPeriodResolver $periodResolver,
        private MonthlyReminderComparisonFilterFactory $comparisonFilterFactory,
        private MonthlyReminderSelfBenchmarkFactory $selfBenchmarkFactory,
        private ProjectionTimeSeriesQuery $timeSeriesQuery,
        private ImportRepository $importRepository,
        private GetOverviewDashboardMetricsQuery $overviewMetricsQuery,
        private ClosedDepartmentMetricsQuery $closedDepartmentMetricsQuery,
        private MonthlyReminderChartBuilder $chartBuilder,
        private HospitalInsightSelector $insightSelector,
        private MonthlyReminderDistributionSegments $distributionSegments,
        private KpiDailyRepository $kpiDailyRepository,
        private ActiveHospitalCounter $activeHospitalCounter,
        private ChartBucketMapper $chartBucketMapper,
        private TranslatorInterface $translator,
        private UrlGeneratorInterface $urlGenerator,
        private ClockInterface $clock,
        #[Autowire(param: 'app.import.cycle.rhythms')]
        private array $rhythmDeadlines = [],
    ) {
    }

    /**
     * Content of the reminder for the hospital's rhythm (#2101, ADR 051): the figures of the reporting period (the
     * month, quarter or year before the one it asks for), compared with the period before; trend chart and import
     * history per ReminderPeriodSeries. Without a chosen rhythm it is the monthly reminder as before.
     */
    public function build(Hospital $hospital, ?\DateTimeImmutable $referenceDate, string $locale): MonthlyReminderContent
    {
        $reference = ($referenceDate ?? $this->clock->now())->setTimezone(new \DateTimeZone(self::TIMEZONE));
        $period = $this->periodResolver->forRhythm($hospital->getSubmissionRhythm(), $reference);
        $unit = $period->unit();
        $hospitalId = (int) $hospital->getId();
        $hospitalIds = [$hospitalId];

        $reportingKey = $period->reportingKey;
        $previousStart = ReminderPeriodSeries::previousReportingStart($period);
        $previousReportingKey = ReminderPeriodSeries::keyOfMonth($unit, $previousStart->format('Y-m'));
        $yearAgoStart = ReminderPeriodSeries::yearAgoReportingStart($period);

        $chart = ReminderPeriodSeries::chart($period);
        // Monthly counts from the chart start, the previous period (a yearly rhythm's previous year lies before its
        // chart) and the same period a year earlier (before a monthly chart, #2275), whichever is first.
        $countsStart = min($chart['start'], $previousStart, $yearAgoStart ?? $chart['start']);
        $monthlyRows = $this->timeSeriesQuery->countByMonthInPeriod($countsStart, null, $hospitalIds);
        $monthlyCounts = $this->chartBucketMapper->monthRowsToBucketCounts($monthlyRows);
        $periodCounts = ReminderPeriodSeries::sumByPeriod($unit, $monthlyCounts);
        $reportingAllocations = $periodCounts[$reportingKey] ?? 0;
        $previousAllocations = $periodCounts[$previousReportingKey] ?? 0;
        $yearAgoAllocations = $yearAgoStart instanceof \DateTimeImmutable
            ? ($periodCounts[ReminderPeriodSeries::keyOfMonth($unit, $yearAgoStart->format('Y-m'))] ?? 0)
            : 0;

        $latestImport = $this->importRepository->findLatestSuccessfulByHospital($hospitalId);
        $daysSinceImport = $this->daysSinceImport($latestImport, $reference);
        // Stale after the rhythm's "late" deadline (ADR 051): 90 days for a monthly rhythm, as before.
        $isStaleImport = null === $daysSinceImport || $daysSinceImport > $this->staleAfterDays($period);
        $isPersonalized = $reportingAllocations >= self::MIN_ALLOCATIONS_PERSONALIZED
            || (null !== $daysSinceImport && $daysSinceImport <= 60);

        $reportingYear = (int) $period->reportingStart->format('Y');
        $reportingMonth = (int) $period->reportingStart->format('n');
        $reportingQuarter = intdiv($reportingMonth - 1, 3) + 1;
        $primaryFilter = match ($unit) {
            'quarter' => $this->comparisonFilterFactory->createPrimaryFilter($hospitalId, StatisticsFilterPeriod::Quarter, $reportingYear, null, $reportingQuarter),
            'year' => $this->comparisonFilterFactory->createPrimaryFilter($hospitalId, StatisticsFilterPeriod::Year, $reportingYear, null),
            default => $this->comparisonFilterFactory->createPrimaryFilter($hospitalId, StatisticsFilterPeriod::Month, $reportingYear, $reportingMonth),
        };
        $selfReport = $this->selfBenchmarkFactory->build($primaryFilter);

        $overviewMetrics = ($this->overviewMetricsQuery)(
            OverviewQueryCriteria::fromPeriodBounds(
                StatisticsPeriodResolver::resolve($primaryFilter),
                $hospitalIds,
            ),
        );
        $closedDepartmentScope = new StatisticsScopeCriteria($hospitalIds);
        $closedDepartmentMetrics = $this->closedDepartmentMetricsQuery->fetchKpis(
            $period->reportingStart,
            $period->reportingEnd,
            $closedDepartmentScope,
        );
        $previousClosedDepartmentMetrics = $this->closedDepartmentMetricsQuery->fetchKpis(
            $previousStart,
            $period->reportingStart,
            $closedDepartmentScope,
        );

        $withPhysicianPercent = $overviewMetrics->scopedTotal > 0
            ? round(100 * $overviewMetrics->withPhysician / $overviewMetrics->scopedTotal, 1)
            : null;

        $physicianMetric = $this->findMetric($selfReport->kpiMetrics, BenchmarkMetricKey::WithPhysician);
        $transportMetric = $this->findMetric($selfReport->kpiMetrics, BenchmarkMetricKey::MeanTransport);
        $resusMetric = $this->findMetric($selfReport->kpiMetrics, BenchmarkMetricKey::Resus);

        $chartCounts = 'month' === $chart['unit'] ? $monthlyCounts : ReminderPeriodSeries::sumByPeriod($chart['unit'], $monthlyCounts);
        $chartBars = $this->chartBuilder->buildFromCounts(
            $chart['keys'],
            array_map(fn (string $key): string => $this->formatChartLabel($chart['unit'], $key, $locale), $chart['keys']),
            $chartCounts,
            // The bar of the reporting period stands out; a yearly chart shows the months of that period, none of them.
            'year' === $unit ? '' : $reportingKey,
        );
        $allocationSeries = array_map(static fn (Dto\MonthlyReminderChartBar $bar): int => $bar->allocationCount, $chartBars);
        $trendKey = $this->chartBuilder->summarizeTrend($allocationSeries);

        $history = ReminderPeriodSeries::importHistory($period);
        $historyEnd = $period->uploadEnd;
        $historyMonths = ReminderPeriodSeries::monthKeys($history['start'], $historyEnd);
        $submissionPeriods = ReminderPeriodSeries::foldStatuses(
            $history['unit'],
            $history['keys'],
            $this->importRepository->monthlySubmissionStatusForHospital($hospitalId, $historyMonths, $history['start']),
        );
        $completedPeriods = \count(array_filter($submissionPeriods, static fn (string $s): bool => 'success' === $s));
        $totalPeriods = \count($history['keys']);

        $rejectionDelta = $this->rejectionRateDelta(
            $hospitalId,
            $period->reportingStart,
            $period->reportingEnd,
            $previousStart,
        );

        $periodParameters = match ($unit) {
            'quarter' => ['period' => StatisticsFilterPeriod::Quarter->value, 'year' => $reportingYear, StatisticsQueryKeys::QUARTER => $reportingQuarter],
            'year' => ['period' => StatisticsFilterPeriod::Year->value, 'year' => $reportingYear],
            default => ['period' => StatisticsFilterPeriod::Month->value, 'year' => $reportingYear, 'month' => $reportingMonth],
        };
        $hospitalScope = ['scope' => StatisticsFilterScope::Hospital->value, 'hospital' => $hospitalId];
        $importCreateUrl = $this->urlGenerator->generate('app_import_new', [], UrlGeneratorInterface::ABSOLUTE_URL);
        $statisticsUrl = $this->urlGenerator->generate('app_stats_dashboard', $hospitalScope + $periodParameters, UrlGeneratorInterface::ABSOLUTE_URL);
        // The monthly report exists for months only; a quarter or a year links to the statistics of that period.
        $reportUrl = 'month' === $unit
            ? $this->urlGenerator->generate('app_stats_reports_show', ['type' => 'monthly'] + $hospitalScope + $periodParameters, UrlGeneratorInterface::ABSOLUTE_URL)
            : $statisticsUrl;
        $selfBenchmarkUrl = $this->urlGenerator->generate('app_stats_benchmarking', $hospitalScope + $periodParameters + [
            StatisticsQueryKeys::COMPARISON_SCOPE => StatisticsFilterScope::Hospital->value,
            StatisticsQueryKeys::COMPARISON_HOSPITAL => $hospitalId,
            StatisticsQueryKeys::COMPARISON_PERIOD => StatisticsFilterPeriod::Last12Months->value,
        ], UrlGeneratorInterface::ABSOLUTE_URL);
        $benchmarkingUrl = $this->urlGenerator->generate('app_stats_benchmarking', $hospitalScope, UrlGeneratorInterface::ABSOLUTE_URL);

        $baselinePeriodLabel = $this->trans('monthly_reminder.baseline.period_label', [], $locale);
        $reportingPeriodLabel = $this->formatPeriod($unit, $period->reportingStart, $locale);

        $allocationMom = $this->chartBuilder->percentChange($reportingAllocations, $previousAllocations);
        $allocationYoy = $yearAgoStart instanceof \DateTimeImmutable ? $this->chartBuilder->percentChange($reportingAllocations, $yearAgoAllocations) : null;

        $insights = $isPersonalized
            ? $this->insightSelector->select(
                $allocationMom,
                $allocationYoy,
                array_values(array_filter([$physicianMetric, $resusMetric])),
                $selfReport->indicationMix,
                $rejectionDelta,
                $selfBenchmarkUrl,
                $baselinePeriodLabel,
                $reportingPeriodLabel,
                $locale,
                periodUnit: $unit,
            )
            : $this->fallbackInsights($benchmarkingUrl, $locale);

        $platformData = $isPersonalized ? [] : $this->platformFallbackData(
            $unit,
            $countsStart,
            $reportingKey,
            $previousReportingKey,
        );

        $uploadPeriodLabel = $this->formatPeriod($unit, $period->uploadStart, $locale);

        $preheader = $this->trans('monthly_reminder.preheader', [
            'period' => $reportingPeriodLabel,
            'count' => $reportingAllocations,
            'delta' => null !== $allocationMom ? $this->formatSignedPercent($allocationMom, $locale) : '—',
            'upload_month' => $uploadPeriodLabel,
            'unit' => $unit,
        ], $locale);

        return new MonthlyReminderContent(
            hospitalName: (string) $hospital->getName(),
            periodUnit: $unit,
            reportingPeriodLabel: $reportingPeriodLabel,
            reportingYear: $reportingYear,
            uploadPeriodLabel: $uploadPeriodLabel,
            preheader: $preheader,
            isPersonalized: $isPersonalized,
            allocationCount: $reportingAllocations,
            allocationMomPercent: $allocationMom,
            lastImportLabel: $this->formatLastImportLabel($latestImport, $locale),
            lastImportStale: $isStaleImport,
            withPhysicianPercent: $withPhysicianPercent,
            withPhysicianBaselineDeltaPp: $physicianMetric?->absoluteDelta,
            baselinePeriodLabel: $baselinePeriodLabel,
            meanTransportMinutes: $transportMetric?->primaryValue,
            meanTransportBaselineDeltaMinutes: $transportMetric?->absoluteDelta,
            trendSummary: '' !== $trendKey ? $this->trans($trendKey, [
                'percent' => LocaleNumberFormat::decimal(abs($this->averageMonthlyChange($allocationSeries)), 1, $locale),
                'unit' => $chart['unit'],
            ], $locale) : '',
            chartBars: $chartBars,
            urgencySegments: $this->distributionSegments->urgencySegments(
                $overviewMetrics->urgencyCounts,
                $overviewMetrics->scopedTotal,
                $locale,
            ),
            urgencyBenchmarkNote: $this->urgencyBenchmarkNote($selfReport, $baselinePeriodLabel, $locale),
            genderSegments: $this->distributionSegments->genderSegments(
                $overviewMetrics->genderCounts,
                $overviewMetrics->scopedTotal,
                $locale,
            ),
            insights: $insights,
            submissionPeriodsCompleted: $completedPeriods,
            submissionPeriodsTotal: $totalPeriods,
            submissionProgressPercent: $totalPeriods > 0 ? (int) round(100 * $completedPeriods / $totalPeriods) : 0,
            submissionPeriods: $submissionPeriods,
            submissionLabels: array_combine(
                $history['keys'],
                array_map(fn (string $key): string => $this->formatTileLabel($history['unit'], $key), $history['keys']),
            ),
            longestSubmissionGapLabel: $this->longestGapLabel($submissionPeriods, $history['keys'], $history['unit'], $locale),
            importCreateUrl: $importCreateUrl,
            statisticsDashboardUrl: $statisticsUrl,
            benchmarkingUrl: $benchmarkingUrl,
            reportUrl: $reportUrl,
            closedDepartmentCount: $closedDepartmentMetrics->closedCount,
            closedDepartmentSharePercent: ClosedDepartmentShareMath::percent(
                $closedDepartmentMetrics->closedCount,
                $closedDepartmentMetrics->totalCount,
            ),
            closedDepartmentMomPercent: OverviewPeriodComparisonService::relativePercentChange(
                $closedDepartmentMetrics->closedCount,
                $previousClosedDepartmentMetrics->closedCount,
            ),
            platformAllocationCount: $platformData['allocationCount'] ?? null,
            platformAllocationMomPercent: $platformData['allocationMomPercent'] ?? null,
            platformActiveHospitals: $platformData['activeHospitals'] ?? null,
            platformImports: $platformData['imports'] ?? null,
        );
    }

    /**
     * The rhythm's "late" deadline (`app.import.cycle.rhythms`); 90 days for a monthly rhythm.
     */
    private function staleAfterDays(ReminderPeriod $period): int
    {
        return $this->rhythmDeadlines[$period->rhythm->value]['overdue_after_days'] ?? self::STALE_IMPORT_DAYS;
    }

    /**
     * @param list<\App\Statistics\Benchmarking\Application\DTO\BenchmarkMetric> $metrics
     */
    private function findMetric(array $metrics, BenchmarkMetricKey $key): ?\App\Statistics\Benchmarking\Application\DTO\BenchmarkMetric
    {
        foreach ($metrics as $metric) {
            if ($metric->key === $key) {
                return $metric;
            }
        }

        return null;
    }

    private function daysSinceImport(?Import $import, \DateTimeImmutable $referenceDate): ?int
    {
        $createdAt = $import?->getCreatedAt();
        if (!$createdAt instanceof \DateTimeImmutable) {
            return null;
        }

        return (int) $createdAt->diff($referenceDate)->days;
    }

    private function formatLastImportLabel(?Import $import, string $locale): string
    {
        $createdAt = $import?->getCreatedAt();
        if (!$createdAt instanceof \DateTimeImmutable) {
            return $this->trans('monthly_reminder.kpi.last_import.none', [], $locale);
        }

        return $this->trans('monthly_reminder.kpi.last_import.date', [
            'date' => $this->formatMonthYear((int) $createdAt->format('Y'), (int) $createdAt->format('n'), $locale),
        ], $locale);
    }

    private function formatMonthYear(int $year, int $month, string $locale): string
    {
        $date = new \DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month));
        $formatted = \IntlDateFormatter::formatObject($date, 'LLLL yyyy', $locale);

        return false !== $formatted ? $formatted : sprintf('%04d-%02d', $year, $month);
    }

    /**
     * "Oktober 2026", "3. Quartal 2026" or "2026".
     */
    private function formatPeriod(string $unit, \DateTimeImmutable $start, string $locale): string
    {
        $pattern = match ($unit) {
            'quarter' => 'QQQQ yyyy',
            'year' => 'yyyy',
            default => 'LLLL yyyy',
        };
        $formatted = \IntlDateFormatter::formatObject($start, $pattern, $locale);

        return false !== $formatted ? $formatted : $start->format('Y-m');
    }

    private function formatChartLabel(string $unit, string $key, string $locale): string
    {
        $start = $this->startOfKey($unit, $key);
        $formatted = \IntlDateFormatter::formatObject($start, 'quarter' === $unit ? 'QQQ yy' : 'MMM', $locale);

        return false !== $formatted ? $formatted : $key;
    }

    /**
     * Short label of an import history tile: "11", "Q3" or "2026".
     */
    private function formatTileLabel(string $unit, string $key): string
    {
        return match ($unit) {
            'quarter' => substr($key, 5),
            'year' => $key,
            default => substr($key, 5, 2),
        };
    }

    private function startOfKey(string $unit, string $key): \DateTimeImmutable
    {
        $year = (int) substr($key, 0, 4);
        $month = match ($unit) {
            'quarter' => 3 * ((int) substr($key, 6, 1) - 1) + 1,
            'year' => 1,
            default => (int) substr($key, 5, 2),
        };

        return new \DateTimeImmutable(\sprintf('%04d-%02d-01', $year, $month));
    }

    /**
     * @param array<string, string|int|float> $parameters
     */
    private function trans(string $id, array $parameters, string $locale): string
    {
        return $this->translator->trans($id, $parameters, 'engagement', $locale);
    }

    private function formatSignedPercent(float $value, string $locale): string
    {
        return LocaleNumberFormat::percent($value, 1, $locale, signed: true);
    }

    /**
     * Difference between two shares: percentage points, not a relative change.
     */
    private function formatSignedPercentagePoints(float $value, string $locale): string
    {
        return LocaleNumberFormat::decimal($value, 1, $locale, signed: true).' '.$this->trans('monthly_reminder.unit.percentage_points', [], $locale);
    }

    private function rejectionRateDelta(
        int $hospitalId,
        \DateTimeImmutable $reportingStart,
        \DateTimeImmutable $reportingEnd,
        \DateTimeImmutable $previousStart,
    ): ?float {
        $current = $this->kpiDailyRepository->rejectionRateForHospitalInRange($hospitalId, $reportingStart, $reportingEnd);
        $previous = $this->kpiDailyRepository->rejectionRateForHospitalInRange(
            $hospitalId,
            $previousStart,
            $reportingStart,
        );
        if (null === $current || null === $previous) {
            return null;
        }

        return round($current - $previous, 1);
    }

    private function urgencyBenchmarkNote(
        \App\Statistics\Benchmarking\Application\DTO\BenchmarkReport $report,
        string $baselinePeriodLabel,
        string $locale,
    ): ?string {
        foreach ($report->urgency->buckets as $bucket) {
            if ('1' !== $bucket->key && 'urgency_1' !== $bucket->key) {
                continue;
            }
            $primaryShare = $bucket->primaryShare;
            $comparisonShare = $bucket->comparisonShare;
            // #1788: no note when a side has no cases.
            if (null === $primaryShare || null === $comparisonShare || abs($primaryShare - $comparisonShare) < 1.0) {
                return null;
            }

            return $this->trans('monthly_reminder.urgency.benchmark', [
                'urgency' => $this->translator->trans(AllocationUrgency::EMERGENCY->label(), [], 'messages', $locale),
                'percent' => LocaleNumberFormat::decimal($primaryShare, 1, $locale),
                'delta' => $this->formatSignedPercentagePoints($primaryShare - $comparisonShare, $locale),
                'baseline' => $baselinePeriodLabel,
            ], $locale);
        }

        return null;
    }

    /**
     * Longest run of periods without a successful import, from two periods on.
     *
     * @param array<string, string> $statuses period key => success|failed|missing
     * @param list<string>          $keys
     */
    private function longestGapLabel(array $statuses, array $keys, string $unit, string $locale): ?string
    {
        $longest = 0;
        $gapStart = null;
        $gapEnd = null;
        $current = 0;
        $currentStart = null;
        $previousKey = null;

        foreach ($keys as $key) {
            if ('success' === ($statuses[$key] ?? 'missing')) {
                if ($current > $longest) {
                    // The gap ends with the last missing period, the one before this success.
                    $longest = $current;
                    $gapStart = $currentStart;
                    $gapEnd = $previousKey;
                }
                $current = 0;
                $currentStart = null;
                $previousKey = $key;

                continue;
            }
            if (0 === $current) {
                $currentStart = $key;
            }
            ++$current;
            $previousKey = $key;
        }

        if ($current > $longest) {
            $longest = $current;
            $gapStart = $currentStart;
            $gapEnd = $previousKey;
        }

        if ($longest < 2 || null === $gapStart || null === $gapEnd) {
            return null;
        }

        return $this->trans('monthly_reminder.submission.gap', [
            'months' => $longest,
            'unit' => $unit,
            'from' => $this->formatPeriod($unit, $this->startOfKey($unit, $gapStart), $locale),
            'to' => $this->formatPeriod($unit, $this->startOfKey($unit, $gapEnd), $locale),
        ], $locale);
    }

    /**
     * @return list<HospitalInsight>
     */
    private function fallbackInsights(string $benchmarkingUrl, string $locale): array
    {
        return [
            new HospitalInsight(
                $this->trans('monthly_reminder.fallback.insight.upload.title', [], $locale),
                $this->trans('monthly_reminder.fallback.insight.upload.body', [], $locale),
                HospitalInsightTrend::Neutral,
            ),
            new HospitalInsight(
                $this->trans('monthly_reminder.fallback.insight.platform.title', [], $locale),
                $this->trans('monthly_reminder.fallback.insight.platform.body', [], $locale),
                HospitalInsightTrend::Neutral,
                $benchmarkingUrl,
            ),
        ];
    }

    /**
     * Platform figures for the reporting period when the hospital has too little data of its own.
     *
     * @return array{allocationCount: int, allocationMomPercent: ?float, activeHospitals: int, imports: int}
     */
    private function platformFallbackData(string $unit, \DateTimeImmutable $start, string $reportingKey, string $previousKey): array
    {
        $buckets = ReminderPeriodSeries::sumByPeriod($unit, $this->chartBucketMapper->monthRowsToBucketCounts(
            $this->timeSeriesQuery->countByMonthInPeriod($start, null, null),
        ));
        $current = $buckets[$reportingKey] ?? 0;
        $previous = $buckets[$previousKey] ?? 0;
        $importBuckets = ReminderPeriodSeries::sumByPeriod($unit, $this->chartBucketMapper->monthRowsToBucketCounts(
            $this->importRepository->countImportsByMonthInRange($start, null),
        ));

        return [
            'allocationCount' => $current,
            'allocationMomPercent' => $this->chartBuilder->percentChange($current, $previous),
            'activeHospitals' => $this->activeHospitalCounter->count(),
            'imports' => $importBuckets[$reportingKey] ?? 0,
        ];
    }

    /**
     * @param list<int> $values
     */
    private function averageMonthlyChange(array $values): float
    {
        $recent = \array_slice($values, -6);
        if (\count($recent) < 2) {
            return 0.0;
        }

        $first = (float) $recent[0];
        $last = (float) $recent[\count($recent) - 1];
        if ($first <= 0.0) {
            return 0.0;
        }

        return (($last - $first) / $first * 100.0) / (float) max(1, \count($recent) - 1);
    }
}
