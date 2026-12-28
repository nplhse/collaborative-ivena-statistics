<?php

declare(strict_types=1);

namespace App\Statistics\ClosedDepartmentAssignments\Application;

use App\Statistics\Application\CellSuppression\CellSuppressionContext;
use App\Statistics\Application\TimeSeries\TimeSeriesDataLevels;
use App\Statistics\ClosedDepartmentAssignments\Application\DTO\ClosedDepartmentAssignmentsCriteria;
use App\Statistics\ClosedDepartmentAssignments\Application\DTO\ClosedDepartmentAssignmentsResult;
use App\Statistics\ClosedDepartmentAssignments\Application\DTO\ClosedDepartmentHeatmapData;
use App\Statistics\ClosedDepartmentAssignments\Application\DTO\ClosedDepartmentKpiSet;
use App\Statistics\ClosedDepartmentAssignments\Application\DTO\ClosedDepartmentNamedCardView;
use App\Statistics\ClosedDepartmentAssignments\Application\DTO\ClosedDepartmentNamedRow;
use App\Statistics\ClosedDepartmentAssignments\Application\DTO\ClosedDepartmentTimeSeries;
use App\Statistics\ClosedDepartmentAssignments\Infrastructure\Query\ClosedDepartmentMetricsQuery;
use App\Statistics\ClosedDepartmentAssignments\Infrastructure\Query\ClosedDepartmentSliceQuery;

final readonly class ClosedDepartmentAssignmentsService
{
    public function __construct(
        private ClosedDepartmentMetricsQuery $metricsQuery,
        private ClosedDepartmentSliceQuery $sliceQuery,
        private ClosedDepartmentAssignmentsAssembler $assembler,
        private TimeSeriesDataLevels $dataLevels,
    ) {
    }

    /**
     * @param CellSuppressionContext|null $cells the viewer's small-cell rule (#1858); null shows every cell
     */
    public function buildSummary(ClosedDepartmentAssignmentsCriteria $criteria, ?CellSuppressionContext $cells = null): ClosedDepartmentAssignmentsResult
    {
        $from = $criteria->period->from;
        $toExclusive = $criteria->period->toExclusive;
        $metrics = $this->metricsQuery->fetchKpis($from, $toExclusive, $criteria->scope, $criteria->drawerFilter);
        // The data levels need the viewer's own hospitals, which the context of an inactive rule no longer carries.
        $viewer = $cells;
        $cells = $this->withHospitals($criteria, $cells, false);
        $hasClosedCases = $metrics->closedCount > 0;
        if (!$hasClosedCases) {
            return ClosedDepartmentAssignmentsResult::forSummary(
                $this->assembler->kpis($metrics, $cells),
                new ClosedDepartmentTimeSeries([], [], []),
                new ClosedDepartmentHeatmapData([], [], [], 0),
                $this->assembler->exploreUrl($criteria),
                false,
            );
        }

        $slice = $this->sliceQuery->fetchSummary($from, $toExclusive, $criteria->scope, $criteria->timeSeriesGrain, $criteria->drawerFilter);

        return ClosedDepartmentAssignmentsResult::forSummary(
            $this->assembler->kpis($metrics, $cells),
            $this->assembler->timeSeries(
                $slice,
                $criteria->timeSeriesGrain,
                $criteria->period,
                cells: $cells,
                levels: $this->dataLevels->forScope($criteria->scope, $criteria->timeSeriesGrain, $viewer),
            ),
            $this->assembler->weekdayDayTimeHeatmap($slice, $cells),
            $this->assembler->exploreUrl($criteria),
            true,
        );
    }

    /**
     * The key figures of {@see self::buildSummary()} without its charts.
     */
    public function buildKpis(ClosedDepartmentAssignmentsCriteria $criteria, ?CellSuppressionContext $cells = null): ClosedDepartmentKpiSet
    {
        return $this->assembler->kpis(
            $this->metricsQuery->fetchKpis($criteria->period->from, $criteria->period->toExclusive, $criteria->scope, $criteria->drawerFilter),
            // Details: the hospitals of the metrics only, not those of the charts.
            $this->withHospitals($criteria, $cells, true),
        );
    }

    /**
     * @return list<ClosedDepartmentNamedCardView>
     */
    public function buildRankingCards(
        ClosedDepartmentAssignmentsCriteria $criteria,
        int $closedCount,
        ?CellSuppressionContext $cells = null,
    ): array {
        $cells = $this->withHospitals($criteria, $cells, false);
        $slice = $this->sliceQuery->fetchRankings(
            $criteria->period->from,
            $criteria->period->toExclusive,
            $criteria->scope,
            $criteria->timeSeriesGrain,
            $criteria->drawerFilter,
        );

        $cards = [];
        foreach (ClosedDepartmentNamedCard::rankingCards() as $card) {
            $rows = $card->rowsFromSlice($slice);
            $cards[] = new ClosedDepartmentNamedCardView(
                $card,
                $this->assembler->namedRows(
                    $rows,
                    $closedCount,
                    $criteria,
                    $card->exploreQueryKey(),
                    cells: $cells,
                    cellKind: $card->sliceKind(),
                    complete: false,
                ),
            );
        }

        return $cards;
    }

    /**
     * @return list<ClosedDepartmentNamedRow>
     */
    public function buildNamedCard(
        ClosedDepartmentAssignmentsCriteria $criteria,
        ClosedDepartmentNamedCard $card,
        int $closedCount,
        ?CellSuppressionContext $cells = null,
    ): array {
        $cells = $this->withHospitals($criteria, $cells, false);
        $slice = $this->sliceQuery->fetchKinds(
            $criteria->period->from,
            $criteria->period->toExclusive,
            $criteria->scope,
            [$card->sliceKind()],
            $criteria->timeSeriesGrain,
            $criteria->drawerFilter,
        );

        // The named card lists every value, so its rows add up to the closed total.
        return $this->assembler->namedRows(
            $card->rowsFromSlice($slice),
            $closedCount,
            $criteria,
            $card->exploreQueryKey(),
            cells: $cells,
            cellKind: $card->sliceKind(),
            complete: true,
        );
    }

    public function buildDetails(ClosedDepartmentAssignmentsCriteria $criteria, ?CellSuppressionContext $cells = null): ClosedDepartmentAssignmentsResult
    {
        $from = $criteria->period->from;
        $toExclusive = $criteria->period->toExclusive;
        $metrics = $this->metricsQuery->fetch($from, $toExclusive, $criteria->scope, $criteria->drawerFilter);
        $slice = $this->sliceQuery->fetchDetails($from, $toExclusive, $criteria->scope, $criteria->timeSeriesGrain, $criteria->drawerFilter);
        $cells = $this->withHospitals($criteria, $cells, true);

        return ClosedDepartmentAssignmentsResult::forDetails(
            $this->assembler->kpis($metrics, $cells),
            $this->assembler->gender($metrics, $cells),
            $this->assembler->urgency($metrics, $criteria, $cells),
            $this->assembler->resources($metrics, $criteria, $cells),
            $this->assembler->clinicalFeatures($metrics, $criteria, $cells),
            $this->assembler->transport($metrics, $slice, $cells),
            [],
            $this->assembler->exploreUrl($criteria),
            $metrics->closedCount > 0,
        );
    }

    /**
     * #1858: the hospitals behind the counts, read only for restricted viewers.
     */
    private function withHospitals(ClosedDepartmentAssignmentsCriteria $criteria, ?CellSuppressionContext $cells, bool $details): ?CellSuppressionContext
    {
        if (!$cells instanceof CellSuppressionContext || !$cells->isActive()) {
            return null;
        }

        $from = $criteria->period->from;
        $toExclusive = $criteria->period->toExclusive;
        $hospitals = $this->metricsQuery->hospitalsByCell($from, $toExclusive, $criteria->scope, $criteria->drawerFilter);
        if (!$details) {
            $hospitals = [
                ...$hospitals,
                ...$this->sliceQuery->closedHospitalsByCell($from, $toExclusive, $criteria->scope, $criteria->timeSeriesGrain, $criteria->drawerFilter),
            ];
        }

        return $cells->with($hospitals);
    }
}
