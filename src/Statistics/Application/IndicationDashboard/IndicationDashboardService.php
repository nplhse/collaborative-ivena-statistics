<?php

declare(strict_types=1);

namespace App\Statistics\Application\IndicationDashboard;

use App\Allocation\Domain\Entity\IndicationNormalized;
use App\Allocation\Infrastructure\Repository\IndicationNormalizedRepository;
use App\Statistics\Application\CellSuppression\CellSuppressionContext;
use App\Statistics\Application\CellSuppression\CellSuppressionLabel;
use App\Statistics\Application\CellSuppression\CellSuppressionReason;
use App\Statistics\Application\DTO\StatisticsDrawerFilter;
use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\Statistics\Application\IndicationDashboard\DTO\IndicationDashboardCriteria;
use App\Statistics\Application\IndicationDashboard\DTO\IndicationDashboardHeader;
use App\Statistics\Application\IndicationDashboard\DTO\IndicationDashboardResult;
use App\Statistics\Application\IndicationDashboard\DTO\IndicationDistributionRow;
use App\Statistics\Application\Insights\InsightDimensionKey;
use App\Statistics\Application\Insights\InsightPopulationFilter;
use App\Statistics\Application\Insights\InsightSubject;
use App\Statistics\Application\TimeSeries\TimeSeriesDataLevels;
use App\Statistics\Application\TimeSeries\TimeSeriesGrain;
use App\Statistics\Infrastructure\Query\IndicationDashboard\IndicationDashboardMetricsQuery;
use App\Statistics\Infrastructure\Query\IndicationDashboard\IndicationDashboardSliceQuery;

final readonly class IndicationDashboardService
{
    public function __construct(
        private IndicationNormalizedRepository $indicationRepository,
        private IndicationDashboardMetricsQuery $metricsQuery,
        private IndicationDashboardSliceQuery $sliceQuery,
        private IndicationInsightEngine $insightEngine,
        private IndicationDashboardAssembler $assembler,
        private CellSuppressionLabel $cellSuppressionLabel,
        private TimeSeriesDataLevels $dataLevels,
    ) {
    }

    public function build(IndicationDashboardCriteria $criteria): ?IndicationDashboardResult
    {
        $indication = $this->indicationRepository->find($criteria->indicationId);
        if (!$indication instanceof IndicationNormalized) {
            return null;
        }

        $subject = new InsightSubject(
            InsightDimensionKey::Indications,
            $criteria->indicationId,
            $indication->getName() ?? '',
            InsightPopulationFilter::indications([$criteria->indicationId]),
            $indication->getCode(),
            $indication->getPublicId()?->toRfc4122(),
        );

        return $this->buildForInsight($subject, $criteria->scope, $criteria->period, $criteria->timeSeriesGrain);
    }

    public function buildForSubject(
        IndicationSubject $subject,
        StatisticsScopeCriteria $scope,
        StatisticsPeriodBounds $period,
        TimeSeriesGrain $timeSeriesGrain = TimeSeriesGrain::Month,
    ): ?IndicationDashboardResult {
        $dimension = IndicationSubjectType::Group === $subject->type
            ? InsightDimensionKey::IndicationGroups
            : InsightDimensionKey::Indications;

        $code = IndicationSubjectType::Single === $subject->type && 1 === \count($subject->indicationIds)
            ? $this->indicationRepository->find($subject->indicationIds[0])?->getCode()
            : null;

        return $this->buildForInsight(
            new InsightSubject(
                $dimension,
                $subject->id,
                $subject->label,
                InsightPopulationFilter::indications($subject->indicationIds),
                $code,
            ),
            $scope,
            $period,
            $timeSeriesGrain,
        );
    }

    /**
     * @param list<string> $disabledInsightIds
     */
    public function buildForInsight(
        InsightSubject $subject,
        StatisticsScopeCriteria $scope,
        StatisticsPeriodBounds $period,
        TimeSeriesGrain $timeSeriesGrain = TimeSeriesGrain::Month,
        array $disabledInsightIds = [],
        ?StatisticsDrawerFilter $drawerFilter = null,
        ?CellSuppressionContext $cells = null,
    ): ?IndicationDashboardResult {
        if ($subject->population->isEmpty()) {
            return null;
        }

        $from = $period->from;
        $toExclusive = $period->toExclusive;

        // #1041: the drawer narrows the subject and the scope baseline alike.
        $metrics = $this->metricsQuery->fetch($subject->population, $from, $toExclusive, $scope, $drawerFilter);
        $slice = $this->sliceQuery->fetch($subject->population, $from, $toExclusive, $scope, $timeSeriesGrain, $drawerFilter, $cells?->isActive() ?? false);

        $total = $metrics->totalIndication;

        // #1858: small cells are hidden from restricted viewers; the hospitals behind them are read only for them.
        $baselineCells = null;
        if ($cells instanceof CellSuppressionContext && $cells->isActive()) {
            $hospitals = $this->metricsQuery->hospitalsByCell($subject->population, $from, $toExclusive, $scope, $drawerFilter);
            $baselineCells = new CellSuppressionContext($cells->ownHospitalIds, $hospitals['baseline']);
            $cells = $cells->with($hospitals['subject'])->with($slice->hospitalsByCell);
        }

        // #2790: means and medians follow the subject's case count and are left out with it. #2869: they also need
        // enough values; then they show the text for values.
        $totalHidden = $cells?->reason('total', $total) instanceof CellSuppressionReason;
        $ageLabel = $totalHidden ? null : $this->observationsLabel($cells?->reason('age_valid', $metrics->ageValidIndication));
        $transportLabel = $totalHidden ? null : $this->observationsLabel($cells?->reason('transport_valid', $metrics->transportValidIndication));
        $medianAge = $totalHidden || null !== $ageLabel ? null : $metrics->medianAgeIndication;
        $meanTransport = $totalHidden || null !== $transportLabel ? null : $metrics->meanTransportMinutesIndication;

        $transportTimeDistribution = $this->assembler->buildTransportTimeDistribution($slice->transportTimeBucketCounts, $total, $cells);
        $ageGroupDistribution = $this->assembler->buildAgeGroupDistribution($slice->ageGroupCounts, $cells);

        return new IndicationDashboardResult(
            new IndicationDashboardHeader(
                $subject->id,
                $subject->label,
                $subject->code,
                $total,
                $subject->publicId,
                $subject->dimension->value,
            ),
            $this->assembler->buildSummaryDeck($slice->genderCounts, $metrics, $cells),
            $this->insightEngine->build($metrics, $disabledInsightIds, $cells, $baselineCells),
            $this->assembler->buildTimeSeries(
                $slice->monthlyRows,
                $timeSeriesGrain,
                $period,
                cells: $cells,
                levels: $this->dataLevels->forScope($scope, $timeSeriesGrain, $cells),
            ),
            $this->assembler->buildDayTimeHeatmap($slice->dayTimeHeatmapCells, $cells),
            $this->assembler->buildShiftHeatmap($slice->shiftHeatmapCells, $cells),
            $this->assembler->buildResourcesDistribution($metrics, $cells),
            $this->assembler->buildTransportDistribution($metrics, $cells),
            $transportTimeDistribution,
            $this->assembler->buildClinicalFeatures($metrics, $cells),
            $ageGroupDistribution,
            $medianAge,
            $metrics,
            $meanTransport,
            $ageLabel,
            $transportLabel,
            // #2996: next to a hidden bar the number of values would help to work the bar out.
            null === $medianAge || null === IndicationDistributionRow::shownCases($ageGroupDistribution) ? null : $metrics->ageValidIndication,
            null === $meanTransport || null === IndicationDistributionRow::shownCases($transportTimeDistribution) ? null : $metrics->transportValidIndication,
        );
    }

    private function observationsLabel(?CellSuppressionReason $reason): ?string
    {
        return $reason instanceof CellSuppressionReason ? $this->cellSuppressionLabel->observationsLabel($reason) : null;
    }
}
