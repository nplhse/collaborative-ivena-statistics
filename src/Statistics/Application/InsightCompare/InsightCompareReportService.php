<?php

declare(strict_types=1);

namespace App\Statistics\Application\InsightCompare;

use App\Statistics\Application\CellSuppression\CellSuppressionContext;
use App\Statistics\Application\InsightCompare\DTO\InsightCompareCriteria;
use App\Statistics\Application\InsightCompare\DTO\InsightCompareHeader;
use App\Statistics\Application\InsightCompare\DTO\InsightCompareInsight;
use App\Statistics\Application\InsightCompare\DTO\InsightCompareReport;
use App\Statistics\Application\Insights\InsightDimensionKey;
use App\Statistics\Benchmarking\Application\BenchmarkCellSuppressor;
use App\Statistics\Benchmarking\Application\BenchmarkHeatmapBuilder;
use App\Statistics\Benchmarking\Application\BenchmarkMetricBuilder;
use App\Statistics\Benchmarking\Infrastructure\Query\Dto\BenchmarkAggregationResult;
use App\Statistics\Infrastructure\Query\InsightCompare\Dto\InsightCompareAggregationResult;
use App\Statistics\Infrastructure\Query\InsightCompare\InsightCompareMetricsQuery;
use App\Statistics\Infrastructure\Query\InsightCompare\InsightCompareSliceQuery;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class InsightCompareReportService
{
    private const int MIN_CASES_WARNING = 10;

    private const int MIN_CASES_RATIOS = 20;

    public function __construct(
        private InsightCompareMetricsQuery $metricsQuery,
        private InsightCompareSliceQuery $sliceQuery,
        private InsightCompareBenchmarkAdapter $benchmarkAdapter,
        private BenchmarkMetricBuilder $benchmarkMetricBuilder,
        private BenchmarkHeatmapBuilder $heatmapBuilder,
        private InsightCompareInsightEngine $insightEngine,
        private TranslatorInterface $translator,
        private BenchmarkCellSuppressor $cellSuppressor,
    ) {
    }

    /**
     * @param list<string> $disabledInsightIds
     */
    public function build(
        InsightCompareCriteria $criteria,
        string $filterLabelA,
        string $filterLabelB,
        array $disabledInsightIds = [],
        ?CellSuppressionContext $cells = null,
    ): InsightCompareReport {
        $metricsResult = $this->metricsQuery->fetch(
            $criteria->subjectA->population,
            $criteria->subjectB->population,
            $criteria->scopeA,
            $criteria->periodA,
            $criteria->scopeB,
            $criteria->periodB,
            $criteria->drawerFilter,
        );

        $sliceRows = $this->sliceQuery->fetch(
            $criteria->subjectA->population,
            $criteria->subjectB->population,
            $criteria->scopeA,
            $criteria->periodA,
            $criteria->scopeB,
            $criteria->periodB,
            $criteria->drawerFilter,
        );

        $aggregation = new InsightCompareAggregationResult(
            $metricsResult->sideA,
            $metricsResult->sideB,
            $sliceRows,
        );

        $benchmark = $this->benchmarkAdapter->toBenchmarkAggregation($aggregation);
        // #1858: small cells of each side are hidden from restricted viewers.
        if ($cells instanceof CellSuppressionContext && $cells->isActive()) {
            [$hospitalsA, $hospitalsB] = $this->metricsQuery->hospitalsByCell(
                $criteria->subjectA->population,
                $criteria->subjectB->population,
                $criteria->scopeA,
                $criteria->periodA,
                $criteria->scopeB,
                $criteria->periodB,
                $criteria->drawerFilter,
            );
            $benchmark = new BenchmarkAggregationResult($benchmark->primary, $benchmark->comparison, $benchmark->distributionRows, $hospitalsA, $hospitalsB);
        }
        $contexts = $this->cellSuppressor->contexts($benchmark, $cells?->isActive() ? $cells->ownHospitalIds : null);

        $totalA = $metricsResult->sideA->total;
        $totalB = $metricsResult->sideB->total;
        $hasInsufficientData = $totalA < self::MIN_CASES_WARNING || $totalB < self::MIN_CASES_WARNING;
        $suppressRatios = $totalA < self::MIN_CASES_RATIOS || $totalB < self::MIN_CASES_RATIOS;

        $dayTimeHeatmap = $this->heatmapBuilder->buildDayTimeCaseDistribution($benchmark);
        $shiftHeatmap = $this->heatmapBuilder->buildShiftCaseDistribution($benchmark);

        $report = new InsightCompareReport(
            new InsightCompareHeader(
                $criteria->subjectA->dimension,
                $criteria->subjectA->id,
                $criteria->subjectA->label,
                $this->dimensionLabel($criteria->subjectA->dimension),
                $filterLabelA,
                $criteria->subjectB->dimension,
                $criteria->subjectB->id,
                $criteria->subjectB->label,
                $this->dimensionLabel($criteria->subjectB->dimension),
                $filterLabelB,
                $totalA,
                $totalB,
            ),
            $this->benchmarkMetricBuilder->buildCompareKpiMetrics($benchmark),
            $this->benchmarkMetricBuilder->buildGenderDistribution($benchmark),
            $this->benchmarkAdapter->buildUrgencyDistribution($metricsResult->sideA, $metricsResult->sideB),
            $this->benchmarkMetricBuilder->buildResourcesDistribution($benchmark),
            $this->benchmarkMetricBuilder->buildClinicalFeaturesDistribution($benchmark),
            $this->benchmarkMetricBuilder->buildTransportTypeDistribution($benchmark),
            $this->benchmarkMetricBuilder->buildAgeGroupDistribution($benchmark),
            $this->benchmarkMetricBuilder->buildTransportTimeDistribution($benchmark),
            $dayTimeHeatmap,
            $shiftHeatmap,
            $this->insightEngine->build($metricsResult->sideA, $metricsResult->sideB, $disabledInsightIds),
            $hasInsufficientData,
            $suppressRatios,
        );

        return null === $contexts ? $report : $this->suppress($report, $benchmark, ...$contexts);
    }

    /**
     * #1858: hidden cells lose count and share; deltas, ratios and insights that compare them are left out.
     */
    private function suppress(
        InsightCompareReport $report,
        BenchmarkAggregationResult $benchmark,
        CellSuppressionContext $sideA,
        CellSuppressionContext $sideB,
    ): InsightCompareReport {
        $header = $report->header;

        return new InsightCompareReport(
            new InsightCompareHeader(
                $header->dimensionA,
                $header->idA,
                $header->labelA,
                $header->dimensionLabelA,
                $header->filterLabelA,
                $header->dimensionB,
                $header->idB,
                $header->labelB,
                $header->dimensionLabelB,
                $header->filterLabelB,
                $header->totalA,
                $header->totalB,
                $this->cellSuppressor->totalLabel($sideA, $header->totalA),
                $this->cellSuppressor->totalLabel($sideB, $header->totalB),
            ),
            $this->cellSuppressor->metrics($report->kpiMetrics, $sideA, $sideB),
            $this->cellSuppressor->partition($report->genderDistribution, $sideA, $sideB),
            $this->cellSuppressor->partition($report->urgencyDistribution, $sideA, $sideB),
            $this->cellSuppressor->singleCells($report->resourcesDistribution, '', $sideA, $sideB),
            $this->cellSuppressor->singleCells($report->clinicalFeaturesDistribution, '', $sideA, $sideB),
            $this->cellSuppressor->partition($report->transportTypeDistribution, $sideA, $sideB),
            $this->cellSuppressor->partition($report->ageGroupDistribution, $sideA, $sideB),
            $this->cellSuppressor->partition($report->transportTimeDistribution, $sideA, $sideB),
            $this->cellSuppressor->dayTimeHeatmap($report->dayTimeHeatmap, $benchmark, $sideA, $sideB),
            $this->cellSuppressor->shiftHeatmap($report->shiftHeatmap, $benchmark, $sideA, $sideB),
            array_values(array_filter(
                $report->insights,
                fn (InsightCompareInsight $insight): bool => $this->cellSuppressor->keepsInsight($insight->id, $benchmark, $sideA, $sideB),
            )),
            $report->hasInsufficientData,
            $report->suppressRatios,
        );
    }

    private function dimensionLabel(InsightDimensionKey $dimension): string
    {
        return $this->translator->trans(
            'stats.insights.dimension.'.str_replace('-', '_', $dimension->value).'.label',
            [],
            'statistics',
        );
    }
}
