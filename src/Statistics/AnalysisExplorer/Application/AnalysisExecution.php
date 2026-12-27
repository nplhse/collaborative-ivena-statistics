<?php

declare(strict_types=1);

namespace App\Statistics\AnalysisExplorer\Application;

use App\Shared\Application\DateTime\DurationClockInterface;
use App\Shared\Infrastructure\Monitoring\Metrics\MetricCatalog;
use App\Shared\Infrastructure\Monitoring\Metrics\OperationalMetrics;
use App\Shared\Infrastructure\Monitoring\Sentry\SentrySpanTracer;
use App\Statistics\AnalysisExplorer\Application\Comparison\ExplorerDataBasisFactory;
use App\Statistics\AnalysisExplorer\Application\Comparison\ExplorerPrivacyGuard;
use App\Statistics\AnalysisExplorer\Application\Comparison\ExplorerReferenceComparisonPolicy;
use App\Statistics\AnalysisExplorer\Application\Comparison\ReferenceComparisonDecision;
use App\Statistics\AnalysisExplorer\Application\DTO\AnalysisExecutionResult;
use App\Statistics\AnalysisExplorer\Domain\AnalysisViewConfig;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisAxisRef;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisRunResult;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisTotals;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDataSourceKey;
use App\Statistics\AnalysisExplorer\Domain\Exception\InvalidExplorerConfigException;
use App\Statistics\AnalysisExplorer\Domain\Exception\UnsupportedAnalysisException;
use App\Statistics\Application\CellSuppression\CellSuppressionViewer;
use App\Statistics\Application\Contract\HospitalAccessInterface;
use App\Statistics\Application\DTO\StatisticsFilterScope;
use App\Statistics\Application\StatisticsSourceDataProbe;
use App\Statistics\Application\TimeSeries\TimeSeriesDataLevels;
use App\User\Domain\Entity\User;
use Psr\Log\LoggerInterface;

final readonly class AnalysisExecution
{
    public function __construct(
        private AnalysisViewConfigNormalizer $configNormalizer,
        private AnalysisViewConfigValidator $configValidator,
        private ExplorerAnalysisQueryFactory $queryFactory,
        private AnalysisRunnerRegistry $runnerRegistry,
        private ExplorerChartPresenter $chartPresenter,
        private ExplorerResultsTablePresenter $tablePresenter,
        private HospitalAccessInterface $hospitalAccess,
        private ExplorerReferenceComparisonPolicy $referenceComparisonPolicy,
        private StatisticsSourceDataProbe $sourceDataProbe,
        private LoggerInterface $logger,
        private SentrySpanTracer $spanTracer,
        private ExplorerPrivacyGuard $privacyGuard,
        private ExplorerDataBasisFactory $dataBasisFactory,
        private TimeSeriesDataLevels $dataLevels,
        private CellSuppressionViewer $viewer,
        private ?OperationalMetrics $metrics = null,
        private ?DurationClockInterface $durations = null,
    ) {
    }

    /**
     * Traced as one `analysis.explorer.run` span; the query spans of the run are its children.
     */
    public function execute(AnalysisViewConfig $config, ?User $user): AnalysisExecutionResult
    {
        $start = $this->durations?->start();
        $execution = $this->spanTracer->trace(
            'analysis.explorer.run',
            'AnalysisExecution::execute',
            fn (): AnalysisExecutionResult => $this->run($config, $user),
            $this->spanData($config),
            static fn (AnalysisExecutionResult $execution): array => [
                'analysis.rows' => \count($execution->result->rows),
                'analysis.outcome' => $execution->emptyReason ?? 'ok',
            ],
        );

        // Runs by data source and outcome, with their duration (#974); no filter values.
        $attributes = ['data_source' => $config->dataSourceKey, 'outcome' => $execution->emptyReason ?? 'ok'];
        $this->metrics?->count(MetricCatalog::STATISTICS_EXPLORER_RUNS, $attributes);
        if (null !== $start && $this->durations instanceof DurationClockInterface) {
            $this->metrics?->distribution(MetricCatalog::STATISTICS_EXPLORER_DURATION, $this->durations->elapsedMilliseconds($start), $attributes);
        }

        return $execution;
    }

    /**
     * Fixed labels and the numeric hospital id only; no filter values.
     *
     * @return array<string, string|int>
     */
    private function spanData(AnalysisViewConfig $config): array
    {
        $filter = $config->statisticsFilter;
        $data = [
            'analysis.data_source' => $config->dataSourceKey->value,
            'analysis.row_dimension' => $config->rowAxis->dimensionKey,
            'analysis.metric' => $config->visualMetricKey->value,
            'scope.type' => $filter->scope->value,
            'period.type' => $filter->period->value,
        ];
        if ($config->columnAxis instanceof AnalysisAxisRef) {
            $data['analysis.column_dimension'] = $config->columnAxis->dimensionKey;
        }
        if (StatisticsFilterScope::Hospital === $filter->scope && \is_int($filter->hospitalId)) {
            $data['hospital_id'] = $filter->hospitalId;
        }

        return $data;
    }

    private function run(AnalysisViewConfig $config, ?User $user): AnalysisExecutionResult
    {
        $normalized = $this->configNormalizer->normalize($config, $user);
        $rewritten = [] !== $this->configNormalizer->diffWarnings($config, $normalized);

        try {
            $this->configValidator->validate($normalized, $user);
        } catch (InvalidExplorerConfigException $exception) {
            return $this->failed($normalized, $rewritten, 'unsupported', $exception->translationKey, $exception->parameters);
        }

        if ($this->hospitalScopeDenied($normalized, $user)) {
            return $this->failed($normalized, $rewritten, 'scope_forbidden');
        }

        // Only the comparison this viewer may see runs and reaches the page (#1346); the stored one stays as it is.
        $comparison = $this->referenceComparisonPolicy->effective($normalized, $user);
        $warningKey = null;
        if ($comparison->dropped) {
            $normalized = $comparison->config;
            $rewritten = true;
            $warningKey = ReferenceComparisonDecision::NOTICE_KEY;
        }

        try {
            $query = $this->queryFactory->create($normalized, $user);
            $result = $this->privacyGuard->run($query, $user, $this->runnerRegistry->prepare($normalized, $query));
            if (!$result instanceof AnalysisRunResult) {
                return $this->failed($normalized, $rewritten, 'withheld', $warningKey);
            }

            $dataBasis = $this->dataBasisFactory->create($query, $result, $user);
            $importsMissing = AnalysisDataSourceKey::Allocations === $query->dataSourceKey
                && $this->dataLevels->isIncomplete($query->scopeCriteria, $query->periodBounds, $this->viewer->context($user));
        } catch (UnsupportedAnalysisException) {
            return $this->failed($normalized, $rewritten, 'unsupported', 'stats.analysis_explorer.unsupported_config');
        } catch (\Throwable $exception) {
            $this->logger->error('Analysis explorer query failed.', [
                'exception' => $exception,
                'dataSource' => $normalized->dataSourceKey->value,
                'rowDimension' => $normalized->rowAxis->dimensionKey,
                'columnDimension' => $normalized->columnAxis?->dimensionKey,
                'metric' => $normalized->visualMetricKey->value,
            ]);

            return $this->failed($normalized, $rewritten, 'query_error', 'stats.analysis_explorer.query_failed');
        }

        $emptyReason = null;
        if ([] === $result->rows) {
            if ([] !== $normalized->filters) {
                $emptyReason = 'filtered';
            } elseif (!$this->sourceDataProbe->hasSourceData($user, $normalized->statisticsFilter)) {
                $emptyReason = 'no_source';
            } elseif (0 === $dataBasis?->included) {
                // Allocations exist, but none has a value for this analysis (#3303).
                $emptyReason = 'no_values';
            } else {
                $emptyReason = 'no_data';
            }
        }

        return new AnalysisExecutionResult(
            config: $normalized,
            result: $result,
            chartSpecs: $this->chartPresenter->buildSpecs($result, $normalized->presentation, $normalized->showsPercentOfSeries()),
            defaultChartType: $this->chartPresenter->defaultChartType($normalized->presentation),
            hasChart: $this->chartPresenter->hasChart($result),
            table: $this->tablePresenter->create($normalized, $result),
            emptyReason: $emptyReason,
            configRewritten: $rewritten,
            warningKey: $warningKey,
            dataBasis: $dataBasis,
            importsMissing: $importsMissing,
        );
    }

    /**
     * @param array<string, string|int|float> $warningParameters
     */
    private function failed(
        AnalysisViewConfig $config,
        bool $rewritten,
        string $emptyReason,
        ?string $warningKey = null,
        array $warningParameters = [],
    ): AnalysisExecutionResult {
        $empty = $this->emptyResult($config);

        return new AnalysisExecutionResult(
            config: $config,
            result: $empty,
            chartSpecs: [],
            defaultChartType: $config->presentation->chartType->value,
            hasChart: false,
            table: $this->tablePresenter->create($config, $empty),
            emptyReason: $emptyReason,
            configRewritten: $rewritten,
            warningKey: $warningKey,
            warningParameters: $warningParameters,
        );
    }

    private function emptyResult(AnalysisViewConfig $config): AnalysisRunResult
    {
        return new AnalysisRunResult(
            title: $config->title,
            metricKeys: $config->metricKeys,
            visualMetricKey: $config->visualMetricKey,
            rowAxis: $config->rowAxis,
            columnAxis: $config->columnAxis,
            rows: [],
            totals: new AnalysisTotals([]),
            measureKey: $config->measureKey,
        );
    }

    private function hospitalScopeDenied(AnalysisViewConfig $config, ?User $user): bool
    {
        $filter = $config->statisticsFilter;
        if (StatisticsFilterScope::Hospital !== $filter->scope) {
            return false;
        }

        $hospitalId = $filter->hospitalId;
        if (!is_int($hospitalId)) {
            return true;
        }

        if (!$user instanceof User) {
            return true;
        }

        return !$this->hospitalAccess->canSelectHospitalScope($user, $hospitalId);
    }
}
