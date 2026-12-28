<?php

declare(strict_types=1);

namespace App\Statistics\Infrastructure\Cache;

use App\Allocation\Application\Contracts\HospitalDataSnapshotReaderInterface;
use App\Shared\Application\DateTime\DurationClockInterface;
use App\Shared\Infrastructure\Doctrine\TableWriteVersion;
use App\Statistics\Application\CellSuppression\CellSuppressionContext;
use App\Statistics\Application\ComparisonPrivacyGate;
use App\Statistics\Application\DTO\StatisticsContext;
use App\Statistics\Application\DTO\StatisticsFilterInput;
use App\Statistics\Application\DTO\StatisticsFilterPeriod;
use App\Statistics\Application\DTO\StatisticsFilterScope;
use App\Statistics\Application\Overview\OverviewExecutiveDashboardAssembler;
use App\Statistics\Application\Overview\OverviewForcedAllocationComparisonFactory;
use App\Statistics\Application\Overview\OverviewSelfBenchmarkFrameFactory;
use App\Statistics\Application\Overview\OverviewTopReportsFactory;
use App\Statistics\Application\StatisticsContextFactory;
use App\Statistics\Application\StatisticsDrawerFilterFactory;
use App\Statistics\Application\StatisticsFilterFactory;
use App\Statistics\Application\StatisticsPeriodResolver;
use App\Statistics\Application\StatisticsQueryKeys;
use App\Statistics\Application\StatisticsScopeResolver;
use App\Statistics\Application\SummarizedReport\TransportTimeProfile\TransportTimeProfileReportType;
use App\Statistics\ClosedDepartmentAssignments\Application\ClosedDepartmentAssignmentsCriteriaFactory;
use App\Statistics\ClosedDepartmentAssignments\Application\ClosedDepartmentAssignmentsService;
use App\Statistics\ClosedDepartmentAssignments\Application\ClosedDepartmentComparisonCheck;
use App\Statistics\ClosedDepartmentAssignments\Application\ClosedDepartmentNamedCard;
use App\Statistics\DataQuality\Infrastructure\Query\DataQualityHospitalAllocationCountsQuery;
use App\Statistics\DataQuality\Infrastructure\Query\DataQualityHospitalLastDataDayQuery;
use App\Statistics\Infrastructure\Query\Overview\GetOverviewDashboardMetricsQuery;
use App\Statistics\Infrastructure\Query\Overview\OverviewQueryCriteria;
use App\Statistics\Infrastructure\Query\ProjectionTimeSeriesQuery;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\Request;

/**
 * Fills the result cache of the overview, the closed department assignments and the transport time profile after the
 * projection changed (#3205), so the first visitor does not pay for the queries over the whole projection.
 *
 * Warmed is the public scope in the default period (last 12 months) and over all time. The views are built through the
 * same factories as the pages, so the cache keys match, and as a viewer without own hospitals: the queries then also
 * read the hospitals behind each cell, which every restricted viewer needs. Other scopes stay lazy.
 *
 * The run stops when the projection changes again, because that change makes new keys and queues the next run.
 */
final readonly class PublicViewsCacheWarmer
{
    /** @var list<StatisticsFilterPeriod> */
    private const array PERIODS = [StatisticsFilterPeriod::Last12Months, StatisticsFilterPeriod::AllTime];

    public function __construct(
        private StatisticsFilterFactory $filterFactory,
        private StatisticsDrawerFilterFactory $drawerFilterFactory,
        private StatisticsContextFactory $contextFactory,
        private StatisticsScopeResolver $scopeResolver,
        private ComparisonPrivacyGate $comparisonPrivacyGate,
        private GetOverviewDashboardMetricsQuery $overviewMetricsQuery,
        private OverviewExecutiveDashboardAssembler $overviewAssembler,
        private ProjectionTimeSeriesQuery $timeSeriesQuery,
        private OverviewTopReportsFactory $overviewTopReports,
        private OverviewSelfBenchmarkFrameFactory $overviewSelfBenchmark,
        private ClosedDepartmentAssignmentsCriteriaFactory $closedDepartmentCriteria,
        private ClosedDepartmentComparisonCheck $closedDepartmentComparison,
        private ClosedDepartmentAssignmentsService $closedDepartments,
        private OverviewForcedAllocationComparisonFactory $forcedAllocationComparison,
        private TransportTimeProfileReportType $transportTimeProfile,
        private DataQualityHospitalAllocationCountsQuery $dataQualityCases,
        private DataQualityHospitalLastDataDayQuery $dataQualityLastDays,
        #[Target('projection_cached')]
        private HospitalDataSnapshotReaderInterface $hospitalSnapshots,
        private TableWriteVersion $tableWriteVersion,
        private DurationClockInterface $durationClock,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param string|null $version the projection write version to warm for; null for the current one. A run stops as
     *                             soon as the projection is at another version.
     *
     * @return int the number of views built, including those already in the cache
     */
    public function warm(?string $version = null): int
    {
        $started = $this->durationClock->start();
        $version ??= $this->tableWriteVersion->of(['allocation_stats_projection']);

        $built = 0;
        $stopped = false;
        foreach (self::PERIODS as $period) {
            // The page request of the view.
            $request = new Request([
                StatisticsQueryKeys::SCOPE => StatisticsFilterScope::Public->value,
                StatisticsQueryKeys::PERIOD => $period->value,
            ]);
            $filter = $this->filterFactory->createFromInput(new StatisticsFilterInput(
                scope: StatisticsFilterScope::Public->value,
                hospital: '',
                cohort: '',
                state: '',
                dispatchArea: '',
                period: $period->value,
                year: null,
                month: null,
                quarter: null,
                hasScopeQueryParameter: true,
            ), null);
            $context = $this->contextFactory->create(null, $filter, drawerFilter: $this->drawerFilterFactory->fromRequest($request));

            foreach ([$this->warmOverview(...), $this->warmClosedDepartments(...), $this->warmTransportTimeProfile(...)] as $warmView) {
                if ($this->tableWriteVersion->of(['allocation_stats_projection']) !== $version) {
                    $stopped = true;
                    break 2;
                }
                $warmView($request, $context, new CellSuppressionContext([]));
                ++$built;
            }
        }

        $this->logger->info('public_views_cache.warmed', [
            'built' => $built,
            'stopped_for_projection_change' => $stopped,
            'duration_ms' => $this->durationClock->elapsedMilliseconds($started),
            'memory_peak_mb' => round(memory_get_peak_usage(true) / 1_048_576, 1),
        ]);

        return $built;
    }

    private function warmOverview(Request $request, StatisticsContext $context, CellSuppressionContext $cells): void
    {
        $scope = $this->scopeResolver->resolveCriteria($context);
        $period = StatisticsPeriodResolver::resolve($context->filter);
        $this->comparisonPrivacyGate->isWithheld(null, $scope, $period, $context->drawerFilter);
        $metrics = ($this->overviewMetricsQuery)(OverviewQueryCriteria::fromPeriodBounds(
            $period,
            $scope->hospitalIds,
            $scope->dispatchAreaId,
            drawerFilter: $context->drawerFilter,
        ));
        $this->overviewAssembler->build($request, $context, $metrics, $cells->with($metrics->hospitalsByCell));
        // The charts of an administrator are read without the hospitals, under a key of their own.
        $this->overviewAssembler->build($request, $context, $metrics);
        $this->overviewTopReports->build(
            $request,
            $context,
            $this->timeSeriesQuery->countCreatedInPeriod($period->from, $period->toExclusive, $scope->hospitalIds, $context->drawerFilter, $scope->dispatchAreaId),
        );
        $this->overviewSelfBenchmark->build($request, $context, '');
    }

    private function warmClosedDepartments(Request $request, StatisticsContext $context, CellSuppressionContext $cells): void
    {
        $criteria = $this->closedDepartmentCriteria->create(
            null,
            $context->filter,
            false,
            $this->drawerFilterFactory->fromRequest($request, ClosedDepartmentAssignmentsCriteriaFactory::HIDDEN_DRAWER_KEYS),
        );
        $this->closedDepartmentComparison->isWithheld(null, $criteria);
        $kpis = $this->closedDepartments->buildSummary($criteria, $cells)->kpis;
        $closedCount = $kpis->closedCount;
        // The overview compares these figures with the previous period (#3199).
        $this->forcedAllocationComparison->create(null, $criteria, $kpis, $cells);
        $this->closedDepartments->buildRankingCards($criteria, $closedCount, $cells);
        $this->closedDepartments->buildNamedCard($criteria, ClosedDepartmentNamedCard::DispatchArea, $closedCount, $cells);
        $this->closedDepartments->buildDetails($criteria, $cells);
    }

    private function warmTransportTimeProfile(Request $request, StatisticsContext $context): void
    {
        // The report has no filter drawer.
        $context = $this->contextFactory->create(null, $context->filter);
        $this->transportTimeProfile->build($context, $request->getLocale());
        $period = StatisticsPeriodResolver::resolve($context->filter);
        $scope = $this->scopeResolver->resolveCriteria($context);
        $this->dataQualityCases->fetch(null, $period, $scope);
        // The temporal data coverage of the data quality rating (#3004).
        $this->hospitalSnapshots->read(array_keys($this->dataQualityLastDays->fetch($period, $scope)));
    }
}
