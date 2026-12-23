<?php

declare(strict_types=1);

namespace App\Statistics\Application\SummarizedReport\Monthly;

use App\Allocation\Domain\Entity\Department;
use App\Allocation\Domain\Entity\Occasion;
use App\Allocation\Domain\Enum\AllocationGender;
use App\Allocation\Domain\Enum\AllocationUrgency;
use App\Kpi\Infrastructure\Repository\KpiDailyRepository;
use App\Shared\Application\Locale\ShareFormatter;
use App\Statistics\Application\CellSuppression\CellSuppressionContext;
use App\Statistics\Application\CellSuppression\CellSuppressionLabel;
use App\Statistics\Application\CellSuppression\CellSuppressionReason;
use App\Statistics\Application\DTO\StatisticsContext;
use App\Statistics\Application\DTO\StatisticsDrawerFilter;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\DTO\StatisticsFilterPeriod;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\Statistics\Application\Insights\HospitalInsight;
use App\Statistics\Application\Insights\HospitalInsightSelector;
use App\Statistics\Application\Overview\OverviewPeriodComparisonService;
use App\Statistics\Application\StatisticsPeriodResolver;
use App\Statistics\Application\StatisticsQueryKeys;
use App\Statistics\Application\StatisticsScopeResolver;
use App\Statistics\Application\StatisticsSourceDataProbe;
use App\Statistics\Application\SummarizedReport\Monthly\Dto\MonthlyReportClosedDepartmentView;
use App\Statistics\Application\SummarizedReport\Monthly\Dto\MonthlyReportSegment;
use App\Statistics\Application\SummarizedReport\Monthly\Dto\MonthlyReportTopRow;
use App\Statistics\Application\SummarizedReport\Monthly\Dto\MonthlyReportView;
use App\Statistics\Application\SummarizedReport\ReportPopulation;
use App\Statistics\Application\TopDiagnosesQuery;
use App\Statistics\Application\TopEntityQuery;
use App\Statistics\Benchmarking\Application\BenchmarkCriteriaFactory;
use App\Statistics\Benchmarking\Application\BenchmarkReportService;
use App\Statistics\Benchmarking\Application\DTO\BenchmarkDistribution;
use App\Statistics\Benchmarking\Application\DTO\BenchmarkDistributionBucket;
use App\Statistics\Benchmarking\Application\DTO\BenchmarkMetric;
use App\Statistics\Benchmarking\Application\DTO\BenchmarkMetricKey;
use App\Statistics\ClosedDepartmentAssignments\Application\ClosedDepartmentShareMath;
use App\Statistics\ClosedDepartmentAssignments\Infrastructure\Query\ClosedDepartmentMetricsQuery;
use App\Statistics\ClosedDepartmentAssignments\Infrastructure\Query\Dto\ClosedDepartmentMetricsRow;
use App\Statistics\Infrastructure\Query\Overview\GetOverviewDashboardMetricsQuery;
use App\Statistics\Infrastructure\Query\Overview\OverviewQueryCriteria;
use App\Statistics\Infrastructure\Query\ProjectionTimeSeriesQuery;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class MonthlyReportBuilder
{
    private const int TOP_LIMIT = 5;

    /** Months in the sparkline of the allocation tile, the report month included (#1239). */
    public const int TREND_MONTHS = 6;

    /** @var array<string, string> */
    private const array GENDER_BAR_CLASSES = [
        'M' => 'bg-primary',
        'F' => 'bg-pink',
        'X' => 'bg-purple',
    ];

    /** @var array<int, string> */
    private const array URGENCY_BAR_CLASSES = [
        1 => 'bg-red',
        2 => 'bg-yellow',
        3 => 'bg-green',
    ];

    public function __construct(
        private MonthlyReportPeriodResolver $periodResolver,
        private StatisticsScopeResolver $scopeResolver,
        private ProjectionTimeSeriesQuery $timeSeriesQuery,
        private GetOverviewDashboardMetricsQuery $overviewMetricsQuery,
        private TopDiagnosesQuery $topDiagnosesQuery,
        private TopEntityQuery $topEntityQuery,
        private ClosedDepartmentMetricsQuery $closedDepartmentMetricsQuery,
        private BenchmarkCriteriaFactory $benchmarkCriteriaFactory,
        private BenchmarkReportService $benchmarkReportService,
        private HospitalInsightSelector $insightSelector,
        private KpiDailyRepository $kpiDailyRepository,
        private TranslatorInterface $translator,
        private UrlGeneratorInterface $urlGenerator,
        private StatisticsSourceDataProbe $sourceDataProbe,
        private CellSuppressionLabel $cellSuppressionLabel,
        private ShareFormatter $shareFormatter,
    ) {
    }

    public function build(
        StatisticsContext $context,
        string $locale,
        ?\DateTimeImmutable $referenceDate = null,
        ?int $year = null,
        ?int $month = null,
        ?CellSuppressionContext $cells = null,
    ): MonthlyReportView {
        $period = $this->periodResolver->resolve($referenceDate, $year, $month);
        $periodLabel = $this->formatMonthYear($period['year'], $period['month'], $locale);

        $monthFilter = $this->filterForMonth($context->filter, $period['year'], $period['month']);
        $monthContext = new StatisticsContext($context->user, $monthFilter, drawerFilter: $context->drawerFilter);

        $population = $this->population($context, $referenceDate, $year, $month);
        $scopeCriteria = $population->scope;
        $bounds = $population->period;
        $drawerFilter = $population->drawer;
        $overviewMetrics = ($this->overviewMetricsQuery)(
            OverviewQueryCriteria::fromPeriodBounds(
                $bounds,
                $scopeCriteria->hospitalIds,
                $scopeCriteria->dispatchAreaId,
                drawerFilter: $drawerFilter,
            ),
        );

        $allocationCount = $overviewMetrics->scopedTotal;
        $hasData = $allocationCount > 0;

        // #1858: small cells are hidden from restricted viewers; changes against another month are left out when
        // either month's cell is hidden.
        $cells = $cells instanceof CellSuppressionContext && $cells->isActive() ? $cells : null;
        $current = $cells?->with($overviewMetrics->hospitalsByCell);
        $previousOverviewMetrics = ($this->overviewMetricsQuery)(
            new OverviewQueryCriteria(
                $period['previousMonthStart'],
                $period['previousMonthEndExclusive'],
                $scopeCriteria->hospitalIds,
                $scopeCriteria->dispatchAreaId,
                drawerFilter: $drawerFilter,
            ),
        );
        $previous = $cells?->with($previousOverviewMetrics->hospitalsByCell);
        $totalHidden = $current?->reason('scoped_total', $allocationCount);
        $transportValuesHidden = $current?->reason('transport_valid', $overviewMetrics->transportValid);
        $previousTotalHidden = $previous?->reason('scoped_total', $previousOverviewMetrics->scopedTotal);
        $yearAgoTotalHidden = null;
        if ($cells instanceof CellSuppressionContext && $hasData) {
            $yearAgoMetrics = ($this->overviewMetricsQuery)(new OverviewQueryCriteria(
                $period['yearAgoMonthStart'],
                $period['yearAgoMonthEndExclusive'],
                $scopeCriteria->hospitalIds,
                $scopeCriteria->dispatchAreaId,
                drawerFilter: $drawerFilter,
            ));
            $yearAgoTotalHidden = $cells->with($yearAgoMetrics->hospitalsByCell)->reason('scoped_total', $yearAgoMetrics->scopedTotal);
        }

        $previousCount = $this->timeSeriesQuery->countCreatedInPeriod(
            $period['previousMonthStart'],
            $period['previousMonthEndExclusive'],
            $scopeCriteria->hospitalIds,
            $context->drawerFilter,
            $scopeCriteria->dispatchAreaId,
        );
        $yearAgoCount = $this->timeSeriesQuery->countCreatedInPeriod(
            $period['yearAgoMonthStart'],
            $period['yearAgoMonthEndExclusive'],
            $scopeCriteria->hospitalIds,
            $context->drawerFilter,
            $scopeCriteria->dispatchAreaId,
        );

        $mom = $hasData && !$totalHidden instanceof CellSuppressionReason && !$previousTotalHidden instanceof CellSuppressionReason
            ? OverviewPeriodComparisonService::relativePercentChange($allocationCount, $previousCount)
            : null;
        $yoy = $hasData && !$totalHidden instanceof CellSuppressionReason && !$yearAgoTotalHidden instanceof CellSuppressionReason
            ? OverviewPeriodComparisonService::relativePercentChange($allocationCount, $yearAgoCount)
            : null;
        $physicianHidden = $current?->reason('with_physician', $overviewMetrics->withPhysician);
        $resusHidden = $current?->reason('resus', $overviewMetrics->resus);

        // #1788: a month without allocations has no share, not 0 %.
        // #2998: shares stay unrounded for the formatter; changes are taken between the rounded shares, as shown.
        $withPhysicianPercent = $hasData
            ? (float) (100 * $overviewMetrics->withPhysician / $allocationCount)
            : null;
        $resusPercent = $hasData
            ? (float) (100 * $overviewMetrics->resus / $allocationCount)
            : null;

        $topDiagnoses = $hasData ? $this->mapTopRows(
            array_map(
                static fn (array $row): array => [
                    'label' => $row['label'],
                    'count' => $row['count'],
                    'hospitalIds' => $row['hospitalIds'],
                ],
                $this->topDiagnosesQuery->fetch($monthContext, self::TOP_LIMIT + 1, $allocationCount)['rows'],
            ),
            $allocationCount,
            $locale,
            $cells,
        ) : [];
        $topOccasions = $hasData ? $this->mapTopRows(
            $this->topEntityQuery->fetch($monthContext, self::TOP_LIMIT + 1, 'occasionId', Occasion::class, $allocationCount)['rows'],
            $allocationCount,
            $locale,
            $cells,
        ) : [];
        $topDepartments = $hasData ? $this->mapTopRows(
            $this->topEntityQuery->fetch($monthContext, self::TOP_LIMIT + 1, 'departmentId', Department::class, $allocationCount)['rows'],
            $allocationCount,
            $locale,
            $cells,
        ) : [];

        $previousMonthLabel = $this->formatMonthYear(
            $period['navigationPreviousYear'],
            $period['navigationPreviousMonth'],
            $locale,
        );
        $benchmarkingUrl = $this->benchmarkingUrl(
            $monthFilter,
            $period['year'],
            $period['month'],
            $period['navigationPreviousYear'],
            $period['navigationPreviousMonth'],
            $drawerFilter,
        );
        $insights = $hasData
            ? $this->buildInsights(
                $monthContext,
                $monthFilter,
                $period,
                $mom,
                $yoy,
                $periodLabel,
                $previousMonthLabel,
                $benchmarkingUrl,
                $locale,
                $drawerFilter,
                $cells,
            )
            : [];

        $urgencySegments = [];
        $genderSegments = [];
        $withPhysicianMomPercent = null;
        $resusMomPercent = null;
        $meanTransportMomMinutes = null;
        if ($hasData) {
            $urgencySegments = $this->urgencySegments(
                $overviewMetrics->urgencyCounts,
                $allocationCount,
                $previousOverviewMetrics->urgencyCounts,
                $previousOverviewMetrics->scopedTotal,
                $locale,
                $current,
                $previous,
            );
            $genderSegments = $this->genderSegments(
                $overviewMetrics->genderCounts,
                $allocationCount,
                $previousOverviewMetrics->genderCounts,
                $previousOverviewMetrics->scopedTotal,
                $locale,
                $current,
                $previous,
            );

            if ($previousOverviewMetrics->scopedTotal > 0 && null !== $withPhysicianPercent && null !== $resusPercent) {
                $previousWithPhysicianPercent = round(
                    100 * $previousOverviewMetrics->withPhysician / $previousOverviewMetrics->scopedTotal,
                    1,
                );
                $previousResusPercent = round(
                    100 * $previousOverviewMetrics->resus / $previousOverviewMetrics->scopedTotal,
                    1,
                );
                $withPhysicianMomPercent = !$physicianHidden instanceof CellSuppressionReason && !$previous?->reason('with_physician', $previousOverviewMetrics->withPhysician) instanceof CellSuppressionReason
                    ? round(round($withPhysicianPercent, 1) - $previousWithPhysicianPercent, 1)
                    : null;
                $resusMomPercent = !$resusHidden instanceof CellSuppressionReason && !$previous?->reason('resus', $previousOverviewMetrics->resus) instanceof CellSuppressionReason
                    ? round(round($resusPercent, 1) - $previousResusPercent, 1)
                    : null;
            }

            // #2790: the mean follows the month's case count, so a hidden count hides the mean and its change. #2869:
            // it also needs enough values, in both months for the change.
            if (
                null !== $overviewMetrics->meanTransportMinutes
                && null !== $previousOverviewMetrics->meanTransportMinutes
                && !$totalHidden instanceof CellSuppressionReason
                && !$previousTotalHidden instanceof CellSuppressionReason
                && !$transportValuesHidden instanceof CellSuppressionReason
                && !$previous?->reason('transport_valid', $previousOverviewMetrics->transportValid) instanceof CellSuppressionReason
            ) {
                $meanTransportMomMinutes = round(
                    $overviewMetrics->meanTransportMinutes - $previousOverviewMetrics->meanTransportMinutes,
                    1,
                );
            }
        }

        // #1041: the overview and the closed-department page read the drawer, so their links keep the report's filter.
        $dashboardParams = [
            ...$this->periodQueryParams($monthFilter, $period['year'], $period['month']),
            ...($drawerFilter?->toQueryParams() ?? []),
        ];
        $dashboardUrl = $this->urlGenerator->generate('app_stats_dashboard', $dashboardParams);
        $closedDepartmentDetailUrl = $this->urlGenerator->generate(
            'app_stats_closed_department_assignments',
            $dashboardParams,
        );
        $closedDepartment = $hasData
            ? $this->closedDepartmentSection(
                $period['monthStart'],
                $period['monthEndExclusive'],
                $period['previousMonthStart'],
                $period['previousMonthEndExclusive'],
                $scopeCriteria,
                $closedDepartmentDetailUrl,
                $locale,
                $drawerFilter,
                $cells,
            )
            : MonthlyReportClosedDepartmentView::empty($closedDepartmentDetailUrl);

        return new MonthlyReportView(
            periodLabel: $periodLabel,
            year: $period['year'],
            month: $period['month'],
            hasData: $hasData,
            allocationCount: $allocationCount,
            withPhysicianPercent: $withPhysicianPercent,
            withPhysicianMomPercent: $withPhysicianMomPercent,
            meanTransportMinutes: $hasData && !$totalHidden instanceof CellSuppressionReason && !$transportValuesHidden instanceof CellSuppressionReason ? $overviewMetrics->meanTransportMinutes : null,
            meanTransportMomMinutes: $meanTransportMomMinutes,
            resusPercent: $resusPercent,
            resusMomPercent: $resusMomPercent,
            urgencySegments: $urgencySegments,
            genderSegments: $genderSegments,
            topDiagnoses: $topDiagnoses,
            topOccasions: $topOccasions,
            topDepartments: $topDepartments,
            closedDepartment: $closedDepartment,
            insights: $insights,
            dailyChart: $this->buildDailyChart(
                $period['monthStart'],
                $period['monthEndExclusive'],
                $scopeCriteria->hospitalIds,
                $locale,
                $drawerFilter,
                $scopeCriteria->dispatchAreaId,
                $cells,
            ),
            importCreateUrl: $this->urlGenerator->generate('app_import_new'),
            dashboardUrl: $dashboardUrl,
            benchmarkingUrl: $benchmarkingUrl,
            previousMonthLabel: $previousMonthLabel,
            previousYear: $period['navigationPreviousYear'],
            previousMonth: $period['navigationPreviousMonth'],
            nextMonthLabel: $period['navigationNextEnabled'] && null !== $period['navigationNextYear'] && null !== $period['navigationNextMonth']
                ? $this->formatMonthYear($period['navigationNextYear'], $period['navigationNextMonth'], $locale)
                : null,
            nextYear: $period['navigationNextYear'],
            nextMonth: $period['navigationNextMonth'],
            nextEnabled: $period['navigationNextEnabled'],
            hasSourceData: $this->sourceDataProbe->hasSourceData($context->user, $monthFilter),
            canImport: $this->sourceDataProbe->canImport($context->user),
            allocationTrend: $hasData
                ? $this->buildAllocationTrend($period['monthStart'], $period['monthEndExclusive'], $scopeCriteria->hospitalIds, $scopeCriteria->dispatchAreaId, $drawerFilter, $locale, $cells)
                : [],
            allocationCountSuppressionLabel: $this->label($totalHidden),
            withPhysicianSuppressionLabel: $this->label($physicianHidden),
            resusSuppressionLabel: $this->label($resusHidden),
            meanTransportSuppressionLabel: $this->label($totalHidden) ?? $this->observationsLabel($transportValuesHidden),
            meanTransportObservations: $hasData && !$totalHidden instanceof CellSuppressionReason && !$transportValuesHidden instanceof CellSuppressionReason && null !== $overviewMetrics->meanTransportMinutes ? $overviewMetrics->transportValid : null,
        );
    }

    /**
     * Allocations per calendar month for the sparkline of the allocation tile (#1239): the report month and the
     * months before it, in the scope and filter drawer of the report, so the last point is the tile's value.
     * Months before the first month with allocations are left out; later months without allocations count as 0.
     * Fewer than two points show no trend.
     *
     * @param list<int>|null $hospitalIds
     *
     * @return list<array{label: string, value: int}>
     */
    private function buildAllocationTrend(
        \DateTimeImmutable $monthStart,
        \DateTimeImmutable $monthEndExclusive,
        ?array $hospitalIds,
        ?int $dispatchAreaId,
        ?StatisticsDrawerFilter $drawerFilter,
        string $locale,
        ?CellSuppressionContext $cells = null,
    ): array {
        $firstMonth = $monthStart->modify(sprintf('-%d months', self::TREND_MONTHS - 1));
        $counts = [];
        foreach ($this->timeSeriesQuery->countByMonthInPeriod($firstMonth, $monthEndExclusive, $hospitalIds, $dispatchAreaId, $drawerFilter) as $row) {
            $counts[sprintf('%04d-%02d', $row['year'], $row['month'])] = $row['count'];
        }

        $trend = [];
        for ($month = $firstMonth; $month < $monthEndExclusive; $month = $month->modify('+1 month')) {
            $count = $counts[$month->format('Y-m')] ?? 0;
            if ([] === $trend && 0 === $count) {
                continue;
            }

            $formatted = \IntlDateFormatter::formatObject($month, 'LLL yyyy', $locale);
            $trend[] = ['label' => false !== $formatted ? $formatted : $month->format('Y-m'), 'value' => $count];
        }

        // #1858: the months add up, so they are one partition; a sparkline cannot show a gap, so it is left out when
        // a month is hidden.
        if ($cells instanceof CellSuppressionContext) {
            $monthCells = [];
            foreach ($counts as $key => $count) {
                $monthCells['month.'.$key] = $count;
            }
            $hospitals = [];
            foreach ($this->timeSeriesQuery->hospitalsByDateInPeriod($firstMonth, $monthEndExclusive, $hospitalIds, false, $dispatchAreaId, $drawerFilter) as $key => $ids) {
                $hospitals['month.'.$key] = $ids;
            }
            if ([] !== $cells->with($hospitals)->partition($monthCells)) {
                return [];
            }
        }

        return \count($trend) >= 2 ? $trend : [];
    }

    /**
     * @param array{
     *     year: int,
     *     month: int,
     *     monthStart: \DateTimeImmutable,
     *     monthEndExclusive: \DateTimeImmutable,
     *     previousMonthStart: \DateTimeImmutable,
     *     previousMonthEndExclusive: \DateTimeImmutable,
     *     yearAgoMonthStart: \DateTimeImmutable,
     *     yearAgoMonthEndExclusive: \DateTimeImmutable,
     *     latestCompletedMonthStart: \DateTimeImmutable,
     *     navigationPreviousYear: int,
     *     navigationPreviousMonth: int,
     *     navigationNextYear: ?int,
     *     navigationNextMonth: ?int,
     *     navigationNextEnabled: bool,
     *     referenceDate: \DateTimeImmutable
     * } $period
     *
     * @return list<HospitalInsight>
     */
    private function buildInsights(
        StatisticsContext $monthContext,
        StatisticsFilter $monthFilter,
        array $period,
        ?float $mom,
        ?float $yoy,
        string $periodLabel,
        string $previousMonthLabel,
        string $benchmarkingUrl,
        string $locale,
        ?StatisticsDrawerFilter $drawerFilter,
        ?CellSuppressionContext $cells = null,
    ): array {
        $previousFilter = $this->filterForMonth(
            $monthFilter,
            $period['navigationPreviousYear'],
            $period['navigationPreviousMonth'],
        );
        $selfReport = $this->benchmarkReportService->buildForOverview(
            $this->benchmarkCriteriaFactory->create($monthContext, $previousFilter),
            $drawerFilter,
            $cells,
        );

        // #1858: an insight compares two months; it is left out when either month's cell is hidden.
        $comparable = static fn (?BenchmarkMetric $metric): bool => $metric instanceof BenchmarkMetric
            && null === $metric->primarySuppressionLabel
            && null === $metric->comparisonSuppressionLabel;
        $physicianMetric = $this->findMetric($selfReport->kpiMetrics, BenchmarkMetricKey::WithPhysician);
        $resusMetric = $this->findMetric($selfReport->kpiMetrics, BenchmarkMetricKey::Resus);
        $indicationMix = new BenchmarkDistribution(
            $selfReport->indicationMix->dimension,
            array_values(array_filter(
                $selfReport->indicationMix->buckets,
                static fn (BenchmarkDistributionBucket $bucket): bool => null === $bucket->primarySuppressionLabel && null === $bucket->comparisonSuppressionLabel,
            )),
        );

        return $this->insightSelector->select(
            $mom,
            $yoy,
            array_values(array_filter([$physicianMetric, $resusMetric], static fn (?BenchmarkMetric $metric): bool => $metric instanceof BenchmarkMetric && $comparable($metric))),
            $indicationMix,
            $this->rejectionRateDelta(
                $monthFilter->hospitalId,
                $period['monthStart'],
                $period['monthEndExclusive'],
                $period['previousMonthStart'],
            ),
            $benchmarkingUrl,
            $previousMonthLabel,
            $periodLabel,
            $locale,
            // The rejection rate counts rejected import rows, which never become allocations and have no urgency,
            // age or other drawer field; with a drawer filter its insight says that it is unfiltered (#1039).
            $drawerFilter instanceof StatisticsDrawerFilter
                ? $this->translator->trans('stats.reports.monthly.insights.rejection_rate_unfiltered', [], 'statistics', $locale)
                : null,
        );
    }

    /**
     * @param list<BenchmarkMetric> $metrics
     */
    private function findMetric(array $metrics, BenchmarkMetricKey $key): ?BenchmarkMetric
    {
        foreach ($metrics as $metric) {
            if ($metric->key === $key) {
                return $metric;
            }
        }

        return null;
    }

    private function rejectionRateDelta(
        ?int $hospitalId,
        \DateTimeImmutable $monthStart,
        \DateTimeImmutable $monthEndExclusive,
        \DateTimeImmutable $previousMonthStart,
    ): ?float {
        if (null === $hospitalId) {
            return null;
        }

        $current = $this->kpiDailyRepository->rejectionRateForHospitalInRange(
            $hospitalId,
            $monthStart,
            $monthEndExclusive,
        );
        $previous = $this->kpiDailyRepository->rejectionRateForHospitalInRange(
            $hospitalId,
            $previousMonthStart,
            $monthStart,
        );
        if (null === $current || null === $previous) {
            return null;
        }

        return round($current - $previous, 1);
    }

    private function benchmarkingUrl(
        StatisticsFilter $filter,
        int $year,
        int $month,
        int $previousYear,
        int $previousMonth,
        ?StatisticsDrawerFilter $drawerFilter,
    ): string {
        // #1041: Benchmarking applies the drawer to both sides, so the link keeps the report's filter.
        $params = [...$this->periodQueryParams($filter, $year, $month), ...($drawerFilter?->toQueryParams() ?? [])];
        $params[StatisticsQueryKeys::COMPARISON_SCOPE] = $filter->scope->value;
        $params[StatisticsQueryKeys::COMPARISON_PERIOD] = StatisticsFilterPeriod::Month->value;
        $params[StatisticsQueryKeys::COMPARISON_YEAR] = $previousYear;
        $params[StatisticsQueryKeys::COMPARISON_MONTH] = $previousMonth;

        if (null !== $filter->hospitalId) {
            $params[StatisticsQueryKeys::COMPARISON_HOSPITAL] = $filter->hospitalId;
        }
        if (null !== $filter->stateId) {
            $params[StatisticsQueryKeys::COMPARISON_STATE] = $filter->stateId;
        }
        if (null !== $filter->dispatchAreaId) {
            $params[StatisticsQueryKeys::COMPARISON_DISPATCH_AREA] = $filter->dispatchAreaId;
        }
        if ($filter->cohortType instanceof \App\Statistics\Application\Cohort\HospitalCohortKey) {
            $params[StatisticsQueryKeys::COMPARISON_COHORT] = $filter->cohortType->value();
        }

        return $this->urlGenerator->generate('app_stats_benchmarking', $params);
    }

    /**
     * @return array<string, int|string>
     */
    private function periodQueryParams(StatisticsFilter $filter, int $year, int $month): array
    {
        return array_filter([
            StatisticsQueryKeys::SCOPE => $filter->scope->value,
            StatisticsQueryKeys::HOSPITAL => $filter->hospitalId,
            StatisticsQueryKeys::STATE => $filter->stateId,
            StatisticsQueryKeys::DISPATCH_AREA => $filter->dispatchAreaId,
            StatisticsQueryKeys::COHORT => $filter->cohortType?->value(),
            StatisticsQueryKeys::PERIOD => StatisticsFilterPeriod::Month->value,
            StatisticsQueryKeys::YEAR => $year,
            StatisticsQueryKeys::MONTH => $month,
        ], static fn (mixed $value): bool => null !== $value && '' !== $value);
    }

    /**
     * The month, scope and drawer every figure of the report counts over.
     */
    public function population(
        StatisticsContext $context,
        ?\DateTimeImmutable $referenceDate = null,
        ?int $year = null,
        ?int $month = null,
    ): ReportPopulation {
        $period = $this->periodResolver->resolve($referenceDate, $year, $month);
        $monthFilter = $this->filterForMonth($context->filter, $period['year'], $period['month']);
        $monthContext = new StatisticsContext($context->user, $monthFilter, drawerFilter: $context->drawerFilter);

        return new ReportPopulation(
            $this->scopeResolver->resolveCriteria($monthContext),
            StatisticsPeriodResolver::resolve($monthFilter),
            // Every number of the report follows the filter drawer, numerators and denominators alike (#1039).
            $context->drawerFilter instanceof StatisticsDrawerFilter && $context->drawerFilter->isActive()
                ? $context->drawerFilter
                : null,
        );
    }

    private function filterForMonth(StatisticsFilter $filter, int $year, int $month): StatisticsFilter
    {
        return new StatisticsFilter(
            $filter->scope,
            $filter->hospitalId,
            $filter->cohortType,
            StatisticsFilterPeriod::Month,
            $year,
            $month,
            null,
            $filter->notice,
            $filter->requiresPublicRedirect,
            $filter->stateId,
            $filter->dispatchAreaId,
        );
    }

    private function closedDepartmentSection(
        \DateTimeImmutable $monthStart,
        \DateTimeImmutable $monthEndExclusive,
        \DateTimeImmutable $previousMonthStart,
        \DateTimeImmutable $previousMonthEndExclusive,
        StatisticsScopeCriteria $scopeCriteria,
        string $detailUrl,
        string $locale,
        ?StatisticsDrawerFilter $drawerFilter,
        ?CellSuppressionContext $cells = null,
    ): MonthlyReportClosedDepartmentView {
        $metrics = $this->closedDepartmentMetricsQuery->fetch($monthStart, $monthEndExclusive, $scopeCriteria, $drawerFilter);
        $previousMetrics = $this->closedDepartmentMetricsQuery->fetchKpis(
            $previousMonthStart,
            $previousMonthEndExclusive,
            $scopeCriteria,
            $drawerFilter,
        );

        // #1858: a hidden count of closed-department assignments hides its share, its change and the number of
        // departments with it.
        $current = $cells?->with($this->closedDepartmentMetricsQuery->hospitalsByCell($monthStart, $monthEndExclusive, $scopeCriteria, $drawerFilter));
        $closedHidden = $current?->reason('closed', $metrics->closedCount);
        if ($closedHidden instanceof CellSuppressionReason) {
            return new MonthlyReportClosedDepartmentView(0, null, null, 0, $metrics->totalDepartmentCount, [], $detailUrl, $this->label($closedHidden));
        }
        $previousHidden = $cells?->with($this->closedDepartmentMetricsQuery->hospitalsByCell($previousMonthStart, $previousMonthEndExclusive, $scopeCriteria, $drawerFilter))
            ->reason('closed', $previousMetrics->closedCount);

        return new MonthlyReportClosedDepartmentView(
            $metrics->closedCount,
            ClosedDepartmentShareMath::percent($metrics->closedCount, $metrics->totalCount),
            $previousHidden instanceof CellSuppressionReason ? null : OverviewPeriodComparisonService::relativePercentChange(
                $metrics->closedCount,
                $previousMetrics->closedCount,
            ),
            $metrics->closedDepartmentCount,
            $metrics->totalDepartmentCount,
            $this->closedUrgencySegments($metrics, $locale, $current),
            $detailUrl,
        );
    }

    /**
     * @return list<MonthlyReportSegment>
     */
    private function closedUrgencySegments(ClosedDepartmentMetricsRow $metrics, string $locale, ?CellSuppressionContext $cells = null): array
    {
        if ($metrics->closedCount <= 0) {
            return [];
        }

        return $this->urgencySegments(
            [
                AllocationUrgency::EMERGENCY->value => $metrics->closedSk1,
                AllocationUrgency::INPATIENT->value => $metrics->closedSk2,
                AllocationUrgency::OUTPATIENT->value => $metrics->closedSk3,
            ],
            $metrics->closedCount,
            [],
            0,
            $locale,
            $cells,
            null,
            'closed.urgency.',
        );
    }

    /**
     * @param list<array{label: string, count: int, entityId?: ?int, publicId?: ?string, hospitalIds?: list<int>}> $rows up to TOP_LIMIT + 1 rows; the extra row is never shown
     *
     * @return list<MonthlyReportTopRow>
     */
    private function mapTopRows(array $rows, int $total, string $locale, ?CellSuppressionContext $cells = null): array
    {
        // #1858: a complete list (no value beyond the limit, also when it fills the limit exactly) shows every value,
        // so its rows add up and get a complement.
        $complete = \count($rows) <= self::TOP_LIMIT;
        $rows = \array_slice($rows, 0, self::TOP_LIMIT);
        $hidden = [];
        if ($cells instanceof CellSuppressionContext) {
            $cases = [];
            $hospitals = [];
            foreach ($rows as $index => $row) {
                $cases['row.'.$index] = $row['count'];
                $hospitals['row.'.$index] = $row['hospitalIds'] ?? [];
            }
            $context = $cells->with($hospitals);
            if ($complete) {
                $hidden = $context->partition($cases);
            } else {
                foreach ($cases as $key => $count) {
                    $reason = $context->reason($key, $count);
                    if ($reason instanceof CellSuppressionReason) {
                        $hidden[$key] = $reason;
                    }
                }
            }
        }

        $mapped = [];
        $rank = 1;
        foreach ($rows as $index => $row) {
            $reason = $hidden['row.'.$index] ?? null;
            $share = $total > 0 ? (float) (100 * $row['count'] / $total) : 0.0;
            $mapped[] = $reason instanceof CellSuppressionReason
                ? new MonthlyReportTopRow($rank, $row['label'], 0, '—', $this->label($reason))
                : new MonthlyReportTopRow(
                    $rank,
                    $row['label'],
                    $row['count'],
                    $this->shareFormatter->format($share, $locale, short: true),
                );
            ++$rank;
        }

        return $mapped;
    }

    /**
     * @param array<int, int> $urgencyCounts
     * @param array<int, int> $previousUrgencyCounts
     *
     * @return list<MonthlyReportSegment>
     */
    private function urgencySegments(
        array $urgencyCounts,
        int $total,
        array $previousUrgencyCounts,
        int $previousTotal,
        string $locale,
        ?CellSuppressionContext $current = null,
        ?CellSuppressionContext $previous = null,
        string $keyPrefix = 'urgency.',
    ): array {
        $hidden = $this->hiddenSegments($current, $urgencyCounts, $keyPrefix, array_map(static fn (AllocationUrgency $case): int => $case->value, AllocationUrgency::cases()));
        $previousHidden = $this->hiddenSegments($previous, $previousUrgencyCounts, $keyPrefix, array_map(static fn (AllocationUrgency $case): int => $case->value, AllocationUrgency::cases()));
        $segments = [];
        foreach (AllocationUrgency::cases() as $case) {
            $segments[] = $this->distributionSegment(
                $this->translator->trans($case->label(), [], 'messages', $locale),
                $urgencyCounts[$case->value] ?? 0,
                $total,
                $previousUrgencyCounts[$case->value] ?? 0,
                $previousTotal,
                self::URGENCY_BAR_CLASSES[$case->value] ?? 'bg-secondary',
                $hidden[$keyPrefix.$case->value] ?? null,
                isset($previousHidden[$keyPrefix.$case->value]),
                $this->translator->trans($case->codeLabel(), [], 'messages', $locale),
            );
        }

        return $segments;
    }

    /**
     * @param array<string, int> $genderCounts
     * @param array<string, int> $previousGenderCounts
     *
     * @return list<MonthlyReportSegment>
     */
    private function genderSegments(
        array $genderCounts,
        int $total,
        array $previousGenderCounts,
        int $previousTotal,
        string $locale,
        ?CellSuppressionContext $current = null,
        ?CellSuppressionContext $previous = null,
    ): array {
        $keys = array_map(static fn (AllocationGender $case): string => $case->value, AllocationGender::cases());
        $hidden = $this->hiddenSegments($current, $genderCounts, 'gender.', $keys);
        $previousHidden = $this->hiddenSegments($previous, $previousGenderCounts, 'gender.', $keys);
        $segments = [];
        foreach (AllocationGender::cases() as $case) {
            $segments[] = $this->distributionSegment(
                $this->translator->trans($case->label(), [], 'messages', $locale),
                $genderCounts[$case->value] ?? 0,
                $total,
                $previousGenderCounts[$case->value] ?? 0,
                $previousTotal,
                self::GENDER_BAR_CLASSES[$case->value] ?? 'bg-secondary',
                $hidden['gender.'.$case->value] ?? null,
                isset($previousHidden['gender.'.$case->value]),
            );
        }

        return $segments;
    }

    /**
     * #1858: the segments of a month add up to its total, so they are one partition.
     *
     * @param array<int|string, int> $counts
     * @param list<int|string>       $keys
     *
     * @return array<string, CellSuppressionReason>
     */
    private function hiddenSegments(?CellSuppressionContext $cells, array $counts, string $prefix, array $keys): array
    {
        if (!$cells instanceof CellSuppressionContext) {
            return [];
        }

        $cases = [];
        foreach ($keys as $key) {
            $cases[$prefix.$key] = $counts[$key] ?? 0;
        }

        return $cells->partition($cases);
    }

    private function distributionSegment(
        string $label,
        int $count,
        int $total,
        int $previousCount,
        int $previousTotal,
        string $barClass,
        ?CellSuppressionReason $hidden = null,
        bool $previousHidden = false,
        ?string $shortLabel = null,
    ): MonthlyReportSegment {
        if ($hidden instanceof CellSuppressionReason) {
            return new MonthlyReportSegment($label, 0, 0.0, $barClass, null, $this->label($hidden), $shortLabel);
        }

        $percent = $total > 0 ? (float) (100 * $count / $total) : 0.0;
        $previousPercent = $previousTotal > 0 && !$previousHidden
            ? round(100 * $previousCount / $previousTotal, 1)
            : null;

        return new MonthlyReportSegment(
            $label,
            $count,
            $percent,
            $barClass,
            null !== $previousPercent ? round(round($percent, 1) - $previousPercent, 1) : null,
            shortLabel: $shortLabel,
        );
    }

    private function label(?CellSuppressionReason $reason): ?string
    {
        return $reason instanceof CellSuppressionReason ? $this->cellSuppressionLabel->label($reason) : null;
    }

    private function observationsLabel(?CellSuppressionReason $reason): ?string
    {
        return $reason instanceof CellSuppressionReason ? $this->cellSuppressionLabel->observationsLabel($reason) : null;
    }

    /**
     * @param list<int>|null $hospitalIds
     *
     * @return array{
     *     chartType: string,
     *     labels: list<string>,
     *     counts: list<int|null>,
     *     suppressedLabels: list<string|null>,
     *     valueLabel: string,
     *     xAxisLabel: string,
     *     yAxisLabel: string
     * }
     */
    private function buildDailyChart(
        \DateTimeImmutable $monthStart,
        \DateTimeImmutable $monthEndExclusive,
        ?array $hospitalIds,
        string $locale,
        ?StatisticsDrawerFilter $drawerFilter,
        ?int $dispatchAreaId,
        ?CellSuppressionContext $cells = null,
    ): array {
        $byDay = $this->timeSeriesQuery->countByDayInPeriod($monthStart, $monthEndExclusive, $hospitalIds, $drawerFilter, $dispatchAreaId);
        // #1858: the days add up to the month, so they are one partition; hidden days are gaps.
        $hidden = [];
        if ($cells instanceof CellSuppressionContext) {
            $dayCells = [];
            foreach ($byDay as $key => $count) {
                $dayCells['day.'.$key] = $count;
            }
            $hospitals = [];
            foreach ($this->timeSeriesQuery->hospitalsByDateInPeriod($monthStart, $monthEndExclusive, $hospitalIds, true, $dispatchAreaId, $drawerFilter) as $key => $ids) {
                $hospitals['day.'.$key] = $ids;
            }
            $hidden = $cells->with($hospitals)->partition($dayCells);
        }
        $labels = [];
        $counts = [];
        $suppressedLabels = [];
        $cursor = $monthStart;
        while ($cursor < $monthEndExclusive) {
            $key = $cursor->format('Y-m-d');
            $labels[] = $cursor->format('j');
            $reason = $hidden['day.'.$key] ?? null;
            $counts[] = $reason instanceof CellSuppressionReason ? null : ($byDay[$key] ?? 0);
            $suppressedLabels[] = $this->label($reason);
            $cursor = $cursor->modify('+1 day');
        }

        $allocationsLabel = $this->translator->trans(
            'stats.reports.monthly.kpi.allocations',
            [],
            'statistics',
            $locale,
        );
        $dayLabel = $this->translator->trans(
            'stats.reports.monthly.chart.day_axis',
            [],
            'statistics',
            $locale,
        );

        return [
            'chartType' => 'bar',
            'labels' => $labels,
            'counts' => $counts,
            'suppressedLabels' => [] === $hidden ? [] : $suppressedLabels,
            'valueLabel' => $allocationsLabel,
            'xAxisLabel' => $dayLabel,
            'yAxisLabel' => $allocationsLabel,
        ];
    }

    private function formatMonthYear(int $year, int $month, string $locale): string
    {
        $date = new \DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month));
        $formatted = \IntlDateFormatter::formatObject($date, 'LLLL yyyy', $locale);

        return false !== $formatted ? $formatted : sprintf('%04d-%02d', $year, $month);
    }
}
