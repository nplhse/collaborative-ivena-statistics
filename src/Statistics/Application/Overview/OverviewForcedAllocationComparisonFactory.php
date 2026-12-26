<?php

declare(strict_types=1);

namespace App\Statistics\Application\Overview;

use App\Statistics\Application\CellSuppression\CellSuppressionContext;
use App\Statistics\Application\Overview\Dto\OverviewForcedAllocationComparison;
use App\Statistics\Benchmarking\Application\BenchmarkReportService;
use App\Statistics\Benchmarking\Application\DTO\BenchmarkMetric;
use App\Statistics\Benchmarking\Application\DTO\BenchmarkMetricFormat;
use App\Statistics\Benchmarking\Application\DTO\BenchmarkMetricKey;
use App\Statistics\ClosedDepartmentAssignments\Application\ClosedDepartmentAssignmentsService;
use App\Statistics\ClosedDepartmentAssignments\Application\ClosedDepartmentComparisonCheck;
use App\Statistics\ClosedDepartmentAssignments\Application\DTO\ClosedDepartmentAssignmentsCriteria;
use App\Statistics\ClosedDepartmentAssignments\Application\DTO\ClosedDepartmentKpiSet;
use App\User\Domain\Entity\User;

/**
 * Forced allocations against the previous period of the same length, by the rules of the overview's KPI tiles
 * ({@see OverviewComparisonPeriodResolver}, #3199).
 */
final readonly class OverviewForcedAllocationComparisonFactory
{
    public function __construct(
        private OverviewComparisonPeriodResolver $comparisonPeriodResolver,
        private ClosedDepartmentComparisonCheck $comparisonCheck,
        private OverviewComparisonCoverage $comparisonCoverage,
        private ClosedDepartmentAssignmentsService $forcedAllocations,
    ) {
    }

    /**
     * @param ClosedDepartmentKpiSet $primary the figures of the criteria's own period
     */
    public function create(
        ?User $viewer,
        ClosedDepartmentAssignmentsCriteria $criteria,
        ClosedDepartmentKpiSet $primary,
        CellSuppressionContext $cells,
    ): OverviewForcedAllocationComparison {
        $comparison = $this->comparisonKpis($viewer, $criteria, $cells);

        return new OverviewForcedAllocationComparison(
            [
                $this->metric(
                    BenchmarkMetricKey::ForcedAllocations,
                    BenchmarkMetricFormat::Count,
                    $primary,
                    $comparison,
                    // A period without any allocation has no count to compare with, not 0 forced allocations.
                    static fn (ClosedDepartmentKpiSet $kpis): ?float => 0 === $kpis->totalCount ? null : (float) $kpis->closedCount,
                ),
                $this->metric(
                    BenchmarkMetricKey::ForcedAllocationShare,
                    BenchmarkMetricFormat::Percent,
                    $primary,
                    $comparison,
                    static fn (ClosedDepartmentKpiSet $kpis): ?float => $kpis->sharePercent,
                ),
            ],
            $comparison instanceof ClosedDepartmentKpiSet,
            $primary->totalCount < BenchmarkReportService::MIN_CASES_RATIOS
                || ($comparison instanceof ClosedDepartmentKpiSet && $comparison->totalCount < BenchmarkReportService::MIN_CASES_RATIOS),
        );
    }

    private function comparisonKpis(?User $viewer, ClosedDepartmentAssignmentsCriteria $criteria, CellSuppressionContext $cells): ?ClosedDepartmentKpiSet
    {
        $period = $this->comparisonPeriodResolver->resolve($criteria->filter);
        if (!$period instanceof OverviewComparisonPeriod) {
            return null;
        }

        $previous = $criteria->withPeriod($period->comparison);

        if ($this->comparisonCheck->isWithheld($viewer, $previous)
            || $this->comparisonCoverage->lacksData($criteria->filter->scope, $criteria->scope, $period)
        ) {
            return null;
        }

        return $this->forcedAllocations->buildKpis($previous, $cells);
    }

    /**
     * @param \Closure(ClosedDepartmentKpiSet): ?float $read
     */
    private function metric(
        BenchmarkMetricKey $key,
        BenchmarkMetricFormat $format,
        ClosedDepartmentKpiSet $primary,
        ?ClosedDepartmentKpiSet $comparison,
        \Closure $read,
    ): BenchmarkMetric {
        $primaryLabel = $primary->closedCountSuppressionLabel;
        $comparisonLabel = $comparison?->closedCountSuppressionLabel;
        $primaryValue = null === $primaryLabel ? $read($primary) : null;
        $comparisonValue = $comparison instanceof ClosedDepartmentKpiSet && null === $comparisonLabel ? $read($comparison) : null;
        $delta = null;
        $relativeDelta = null;
        $ratio = null;
        if (null !== $primaryValue && null !== $comparisonValue) {
            $delta = $primaryValue - $comparisonValue;
            // Relative change and ratio are undefined against 0 (#1252).
            if ($comparisonValue > 0.0) {
                $relativeDelta = $delta / $comparisonValue * 100.0;
                $ratio = $primaryValue / $comparisonValue;
            }
        }

        return new BenchmarkMetric(
            $key,
            $primaryValue,
            $comparisonValue,
            $delta,
            $relativeDelta,
            $ratio,
            $format,
            primarySuppressionLabel: $primaryLabel,
            comparisonSuppressionLabel: $comparisonLabel,
        );
    }
}
