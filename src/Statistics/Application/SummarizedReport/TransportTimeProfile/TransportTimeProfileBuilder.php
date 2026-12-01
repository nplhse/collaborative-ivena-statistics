<?php

declare(strict_types=1);

namespace App\Statistics\Application\SummarizedReport\TransportTimeProfile;

use App\Statistics\AnalysisExplorer\Application\ExplorerAnalysisSummaryLabelResolverInterface;
use App\Statistics\AnalysisExplorer\Domain\Enum\ExplorerQueryKeys;
use App\Statistics\Application\CellSuppression\CellSuppressionContext;
use App\Statistics\Application\CellSuppression\CellSuppressionLabel;
use App\Statistics\Application\CellSuppression\CellSuppressionReason;
use App\Statistics\Application\DTO\StatisticsContext;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\DTO\StatisticsFilterScope;
use App\Statistics\Application\IsochroneOriginMap\IsochroneOriginHeatmapAssembler;
use App\Statistics\Application\Mapping\StatisticsTransportTimeBucketSql;
use App\Statistics\Application\StatisticsPeriodResolver;
use App\Statistics\Application\StatisticsQueryKeys;
use App\Statistics\Application\StatisticsScopeResolver;
use App\Statistics\Application\StatisticsSourceDataProbe;
use App\Statistics\Application\SummarizedReport\ReportPopulation;
use App\Statistics\Application\SummarizedReport\TransportTimeProfile\Dto\TransportTimeProfileMatrixSection;
use App\Statistics\Application\SummarizedReport\TransportTimeProfile\Dto\TransportTimeProfileView;
use App\Statistics\GenericAnalysis\Application\Contract\GenericAnalysisEntityLabelResolverInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class TransportTimeProfileBuilder
{
    public function __construct(
        private StatisticsScopeResolver $scopeResolver,
        private TransportTimeProfileSliceQueryInterface $sliceQuery,
        private TransportTimeProfileAssembler $assembler,
        private TransportTimeProfileInsightGenerator $insightGenerator,
        private GenericAnalysisEntityLabelResolverInterface $entityLabelResolver,
        private ExplorerAnalysisSummaryLabelResolverInterface $summaryLabelResolver,
        private TranslatorInterface $translator,
        private UrlGeneratorInterface $urlGenerator,
        private IsochroneOriginHeatmapAssembler $isochroneAssembler,
        private StatisticsSourceDataProbe $sourceDataProbe,
        private TransportTimeProfileCellSuppressor $cellSuppressor,
        private CellSuppressionLabel $cellSuppressionLabel,
    ) {
    }

    /**
     * Scope and period the profile counts over; the drawer is not offered on this report.
     */
    public function population(StatisticsContext $context): ReportPopulation
    {
        return new ReportPopulation(
            $this->scopeResolver->resolveCriteria($context),
            StatisticsPeriodResolver::resolve($context->filter),
        );
    }

    public function build(StatisticsContext $context, string $locale, ?CellSuppressionContext $cells = null): TransportTimeProfileView
    {
        $scopeCriteria = $this->scopeResolver->resolveCriteria($context);
        $periodBounds = StatisticsPeriodResolver::resolve($context->filter);
        $slice = $this->sliceQuery->fetch($scopeCriteria, $periodBounds);
        // #1858: small cells are hidden from restricted viewers; the hospitals behind them are read only for them.
        $cells = $cells instanceof CellSuppressionContext && $cells->isActive()
            ? $cells->with($this->sliceQuery->hospitalsByCell($scopeCriteria, $periodBounds))
            : null;

        $bucketLabels = $this->bucketLabels($locale);
        $scopeLabel = $this->summaryLabelResolver->scopeLabel($context->filter, $context->user, $locale);
        $periodLabel = $this->summaryLabelResolver->periodLabel($context->filter, $locale);
        $allocationCount = $slice->allocationTotal();
        $knownTotal = $slice->knownTotal();
        $hasData = $allocationCount > 0;

        $totalHidden = $cells?->reason('total', $allocationCount);
        $contextLine = $totalHidden instanceof CellSuppressionReason
            ? sprintf('%s · %s · %s', $scopeLabel, $periodLabel, $this->cellSuppressionLabel->label($totalHidden))
            : $this->translator->trans(
                'stats.reports.transport_time_profile.context',
                [
                    'scope' => $scopeLabel,
                    'period' => $periodLabel,
                    'count' => $allocationCount,
                ],
                'statistics',
                $locale,
            );

        $filterParams = $this->filterQueryParams($context->filter);
        $departmentIds = $this->collectIds($slice->departmentsByBucket);
        $specialityIds = $this->collectIds($slice->specialitiesByBucket);
        $indicationIds = $this->collectIds($slice->indicationsByBucket);

        $departmentNames = $this->entityLabelResolver->resolve('department', $departmentIds);
        $specialityNames = $this->entityLabelResolver->resolve('speciality', $specialityIds);
        $indicationNames = $this->entityLabelResolver->resolve('indication', $indicationIds);

        $indicationUrls = [];
        foreach ($indicationIds as $id) {
            $indicationUrls[$id] = $this->urlGenerator->generate(
                'app_stats_insights_show',
                ['dimension' => 'indications', 'id' => $id] + $filterParams,
            );
        }

        $departmentsUrl = $this->urlGenerator->generate(
            'app_stats_top_lists_show',
            ['report' => 'top_departments'] + $filterParams,
        );
        $specialitiesUrl = $this->urlGenerator->generate(
            'app_stats_top_lists_show',
            ['report' => 'top_specialities'] + $filterParams,
        );
        $explorerUrl = $this->urlGenerator->generate(
            'app_stats_analysis_explorer_view',
            // #1875: the explorer keeps the report's scope and period.
            ['view' => 'transport-time-bucket-distribution', ExplorerQueryKeys::USE_PAGE_SCOPE => '1'] + $filterParams,
        );

        $matrix = $hasData && $knownTotal > 0
            ? $this->assembler->matrix(
                $slice,
                $locale,
                $departmentNames,
                $specialityNames,
                $indicationNames,
                $indicationUrls,
                $departmentsUrl,
                $specialitiesUrl,
            )
            : [];
        $chartSpecs = $hasData && $knownTotal > 0
            ? $this->assembler->chartSpecs($slice, $bucketLabels, $locale)
            : [];
        $volume = $this->assembler->volumeByBucket($slice);
        $unknownCount = $slice->unknownCount;
        if ($cells instanceof CellSuppressionContext) {
            [$matrix, $hiddenBuckets] = $this->cellSuppressor->apply($matrix, $cells);
            $chartSpecs = $this->suppressChartSpecs($chartSpecs, $matrix, $hiddenBuckets);
            // Insights compare buckets; a hidden bucket takes no part, nor does a hidden cell (see the generator).
            foreach (array_keys($hiddenBuckets) as $bucket) {
                $volume[$bucket] = 0;
            }
            if ($cells->reason('unknown', $unknownCount) instanceof CellSuppressionReason) {
                $unknownCount = 0;
            }
        }
        $insights = $hasData && $knownTotal > 0
            ? $this->insightGenerator->generate($volume, $matrix, $bucketLabels, $knownTotal, $locale)
            : [];
        [$matrixSections, $rankedSections] = $this->partitionMatrix($matrix);

        $geographicMapPayload = null;
        if (StatisticsFilterScope::Hospital === $context->filter->scope) {
            $heatmap = $this->isochroneAssembler->build(
                $context->filter,
                $scopeCriteria,
                $periodBounds,
                null,
                $context->drawerFilter?->departmentWasClosed,
                $context->drawerFilter,
            );
            $geographicMapPayload = $heatmap?->mapPayload();
        }

        return new TransportTimeProfileView(
            hasData: $hasData,
            allocationCount: $allocationCount,
            knownTransportCount: $knownTotal,
            unknownTransportCount: $unknownCount,
            contextLine: $contextLine,
            scopeLabel: $scopeLabel,
            periodLabel: $periodLabel,
            importCreateUrl: $this->urlGenerator->generate('app_import_new'),
            dashboardUrl: $this->urlGenerator->generate('app_stats_dashboard', $filterParams),
            explorerTransportTimeUrl: $explorerUrl,
            bucketLabels: $bucketLabels,
            chartSpecs: $chartSpecs,
            insights: $insights,
            matrixSections: $matrixSections,
            rankedSections: $rankedSections,
            drawerFilterActive: false,
            geographicMapPayload: $geographicMapPayload,
            hasSourceData: $this->sourceDataProbe->hasSourceData($context->user, $context->filter),
            canImport: $this->sourceDataProbe->canImport($context->user),
        );
    }

    /**
     * #1858: hidden bucket columns have no bar; a stacked share chart leaves out a bucket with a hidden cell, because
     * its other segments would give the hidden one away.
     *
     * @param array<string, array<string, mixed>>     $chartSpecs
     * @param list<TransportTimeProfileMatrixSection> $sections
     * @param array<string, string>                   $hiddenBuckets
     *
     * @return array<string, array<string, mixed>>
     */
    private function suppressChartSpecs(array $chartSpecs, array $sections, array $hiddenBuckets): array
    {
        $buckets = StatisticsTransportTimeBucketSql::DISPLAY_BUCKET_KEYS;
        $hiddenBySection = [];
        foreach ($sections as $section) {
            foreach ($section->rows as $row) {
                foreach ($row->cells as $bucket => $cell) {
                    if (null !== $cell->suppressionLabel) {
                        $hiddenBySection[$section->key][(string) $bucket] = $cell->suppressionLabel;
                    }
                }
            }
        }

        if (isset($chartSpecs['cases']) && [] !== $hiddenBuckets) {
            $counts = \is_array($chartSpecs['cases']['counts'] ?? null) ? $chartSpecs['cases']['counts'] : [];
            $labels = [];
            foreach ($buckets as $index => $bucket) {
                $labels[] = $hiddenBuckets[$bucket] ?? null;
                if (isset($hiddenBuckets[$bucket])) {
                    $counts[$index] = null;
                }
            }
            $chartSpecs['cases']['counts'] = $counts;
            $chartSpecs['cases']['suppressedLabels'] = $labels;
        }

        foreach (['gender', 'urgency'] as $key) {
            $hidden = $hiddenBySection[$key] ?? [];
            if (!isset($chartSpecs[$key]) || [] === $hidden) {
                continue;
            }
            $series = \is_array($chartSpecs[$key]['series'] ?? null) ? $chartSpecs[$key]['series'] : [];
            foreach ($series as $seriesIndex => $entry) {
                if (!\is_array($entry) || !\is_array($entry['data'] ?? null)) {
                    continue;
                }
                foreach ($buckets as $index => $bucket) {
                    if (isset($hidden[$bucket])) {
                        $entry['data'][$index] = 0.0;
                    }
                }
                $series[$seriesIndex] = $entry;
            }
            $chartSpecs[$key]['series'] = $series;
        }

        return $chartSpecs;
    }

    /**
     * @param list<TransportTimeProfileMatrixSection> $sections
     *
     * @return array{0: list<TransportTimeProfileMatrixSection>, 1: list<TransportTimeProfileMatrixSection>}
     */
    private function partitionMatrix(array $sections): array
    {
        $composition = [];
        $ranked = [];
        foreach ($sections as $section) {
            if (\in_array($section->key, ['departments', 'specialities', 'indications'], true)) {
                $ranked[] = $section;
            } else {
                $composition[] = $section;
            }
        }

        return [$composition, $ranked];
    }

    /**
     * @return array<string, string>
     */
    private function bucketLabels(string $locale): array
    {
        $labels = [];
        foreach (StatisticsTransportTimeBucketSql::DISPLAY_BUCKET_KEYS as $key) {
            $labels[$key] = $this->translator->trans(
                StatisticsTransportTimeBucketSql::translationKey($key),
                [],
                'statistics',
                $locale,
            );
        }

        return $labels;
    }

    /**
     * @param array<string, list<array{id: int, count: int}>> $ranked
     *
     * @return list<int>
     */
    private function collectIds(array $ranked): array
    {
        $ids = [];
        foreach ($ranked as $items) {
            foreach ($items as $item) {
                $ids[] = $item['id'];
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * @return array<string, scalar>
     */
    private function filterQueryParams(StatisticsFilter $filter): array
    {
        return array_filter(
            [
                StatisticsQueryKeys::SCOPE => $filter->scope->value,
                StatisticsQueryKeys::HOSPITAL => $filter->hospitalId,
                StatisticsQueryKeys::STATE => $filter->stateId,
                StatisticsQueryKeys::DISPATCH_AREA => $filter->dispatchAreaId,
                StatisticsQueryKeys::COHORT => $filter->cohortType?->value(),
                StatisticsQueryKeys::PERIOD => $filter->period->value,
                StatisticsQueryKeys::YEAR => $filter->referenceYear,
                StatisticsQueryKeys::MONTH => $filter->referenceMonth,
                StatisticsQueryKeys::QUARTER => $filter->referenceQuarter,
            ],
            static fn (mixed $value): bool => null !== $value && '' !== $value,
        );
    }
}
