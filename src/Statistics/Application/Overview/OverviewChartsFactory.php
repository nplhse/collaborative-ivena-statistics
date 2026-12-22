<?php

declare(strict_types=1);

namespace App\Statistics\Application\Overview;

use App\Statistics\Application\CellSuppression\CellSuppressionContext;
use App\Statistics\Application\CellSuppression\CellSuppressionLabel;
use App\Statistics\Application\CellSuppression\CellSuppressionReason;
use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\Statistics\Application\IndicationDashboard\DTO\IndicationDistributionRow;
use App\Statistics\Application\IndicationDashboard\DTO\IndicationHeatmapData;
use App\Statistics\Application\IndicationDashboard\IndicationDashboardAssembler;
use App\Statistics\Application\Mapping\AllocationStatsTransportTypeProjectionCode;
use App\Statistics\Application\Overview\Dto\OverviewChartsViewModel;
use App\Statistics\Application\TimeSeries\TimeSeriesDataLevels;
use App\Statistics\Infrastructure\Query\Overview\Dto\OverviewDashboardMetricsResult;
use App\Statistics\Infrastructure\Query\Overview\Dto\OverviewSliceData;
use App\Statistics\Infrastructure\Query\Overview\OverviewQueryCriteria;
use App\Statistics\Infrastructure\Query\Overview\OverviewSliceQuery;

final readonly class OverviewChartsFactory
{
    public function __construct(
        private OverviewSliceQuery $sliceQuery,
        private IndicationDashboardAssembler $indicationDashboardAssembler,
        private CellSuppressionLabel $cellSuppressionLabel,
        private TimeSeriesDataLevels $dataLevels,
    ) {
    }

    public function build(
        OverviewQueryCriteria $criteria,
        OverviewDashboardMetricsResult $metrics,
        ?CellSuppressionContext $cells = null,
    ): OverviewChartsViewModel {
        $slice = ($this->sliceQuery)($criteria, $cells?->isActive() ?? false);
        $total = $metrics->scopedTotal;
        $cells = $cells?->with($slice->hospitalsByCell);

        $dayTimeHeatmap = $this->indicationDashboardAssembler->buildDayTimeHeatmap($slice->dayTimeHeatmapCells, $cells);
        $shiftHeatmap = $this->indicationDashboardAssembler->buildShiftHeatmap($slice->shiftHeatmapCells, $cells);
        $timeSeries = $this->indicationDashboardAssembler->buildTimeSeries(
            $slice->monthlyRows,
            $criteria->timeSeriesGrain,
            new StatisticsPeriodBounds($criteria->from, $criteria->toExclusive),
            cells: $cells,
            levels: $this->dataLevels->forScope(
                new StatisticsScopeCriteria($criteria->hospitalIds, dispatchAreaId: $criteria->dispatchAreaId),
                $criteria->timeSeriesGrain,
                $cells,
            ),
        );

        return new OverviewChartsViewModel(
            [
                'timeSeries' => [
                    'labels' => $timeSeries->labels,
                    'values' => $timeSeries->values,
                    'suppressedLabels' => $timeSeries->suppressedLabels,
                    'levels' => $timeSeries->levels,
                ],
                'heatmapDayTime' => $this->heatmapPayload($dayTimeHeatmap),
                'heatmapShift' => $this->heatmapPayload($shiftHeatmap),
            ],
            $this->indicationDashboardAssembler->buildAgeGroupDistribution($metrics->ageGroupCounts, $cells),
            $this->buildTransportDistribution($slice, $total, $cells),
            $this->indicationDashboardAssembler->buildTransportTimeDistribution($slice->transportTimeBucketCounts, $total, $cells),
        );
    }

    /**
     * @return list<IndicationDistributionRow>
     */
    private function buildTransportDistribution(OverviewSliceData $slice, int $total, ?CellSuppressionContext $cells): array
    {
        $rows = [];
        $counts = $slice->transportTypeBucketCounts;
        $cases = [];
        foreach (AllocationStatsTransportTypeProjectionCode::displayOrder() as $case) {
            $cases['transport_type.'.$case->value] = $counts[(string) $case->value] ?? 0;
        }
        // #1858: ground and air add up to the cases with a transport type.
        $hidden = $cells instanceof CellSuppressionContext ? $cells->partition($cases) : [];

        foreach (AllocationStatsTransportTypeProjectionCode::displayOrder() as $case) {
            $bucketKey = (string) $case->value;
            $count = $counts[$bucketKey] ?? 0;
            $label = match ($case) {
                AllocationStatsTransportTypeProjectionCode::Ground => 'stats.indication.transport.ground',
                AllocationStatsTransportTypeProjectionCode::Air => 'stats.indication.transport.air',
            };

            $reason = $hidden['transport_type.'.$case->value] ?? null;
            $rows[] = $reason instanceof CellSuppressionReason
                ? new IndicationDistributionRow($label, 0, 0.0, $this->cellSuppressionLabel->label($reason))
                : new IndicationDistributionRow($label, $count, $total > 0 ? (float) (100 * $count / $total) : 0.0);
        }

        return $rows;
    }

    /**
     * @return array{rowLabels:list<string>,columnLabels:list<string>,matrix:list<list<int|null>>,max:int,suppressedLabels:list<list<string|null>>}
     */
    private function heatmapPayload(IndicationHeatmapData $heatmap): array
    {
        return [
            'rowLabels' => $heatmap->rowLabels,
            'columnLabels' => $heatmap->columnLabels,
            'matrix' => $heatmap->matrix,
            'max' => $heatmap->maxCount,
            'suppressedLabels' => $heatmap->suppressedLabels,
        ];
    }
}
