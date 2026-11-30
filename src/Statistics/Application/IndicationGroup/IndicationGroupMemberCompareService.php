<?php

declare(strict_types=1);

namespace App\Statistics\Application\IndicationGroup;

use App\Allocation\Infrastructure\Repository\IndicationNormalizedRepository;
use App\Statistics\Application\CellSuppression\CellSuppressionContext;
use App\Statistics\Application\CellSuppression\CellSuppressionLabel;
use App\Statistics\Application\CellSuppression\CellSuppressionReason;
use App\Statistics\Application\DTO\StatisticsDrawerFilter;
use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\Statistics\Application\IndicationDashboard\IndicationSubject;
use App\Statistics\Infrastructure\Query\IndicationGroup\IndicationGroupMemberMetricsQuery;

final readonly class IndicationGroupMemberCompareService
{
    public function __construct(
        private IndicationGroupMemberMetricsQuery $memberMetricsQuery,
        private IndicationNormalizedRepository $indicationRepository,
        private CellSuppressionLabel $cellSuppressionLabel,
    ) {
    }

    /**
     * @return list<array{
     *     indicationId: int,
     *     label: string,
     *     total: int,
     *     withPhysicianShare: float,
     *     resusShare: float,
     *     urgencyEmergencyShare: float,
     *     shareWithinGroup: float,
     *     suppressionLabel: ?string
     * }>
     */
    public function buildMemberRows(
        IndicationSubject $subject,
        StatisticsScopeCriteria $scope,
        StatisticsPeriodBounds $period,
        ?StatisticsDrawerFilter $drawerFilter = null,
        ?CellSuppressionContext $cells = null,
    ): array {
        $rows = $this->memberMetricsQuery->fetch(
            $subject->indicationIds,
            $period->from,
            $period->toExclusive,
            $scope,
            $drawerFilter,
        );

        $groupTotal = array_sum(array_column($rows, 'total'));
        // #1858: the members add up to the group total, so they are one partition.
        $hidden = [];
        if ($cells instanceof CellSuppressionContext && $cells->isActive()) {
            $memberCells = [];
            foreach ($rows as $row) {
                $memberCells['member.'.$row['indicationId']] = $row['total'];
            }
            $hidden = $cells->with(array_combine(
                array_map(static fn (array $row): string => 'member.'.$row['indicationId'], $rows),
                array_column($rows, 'hospitalIds'),
            ))->partition($memberCells);
        }
        $result = [];

        foreach ($rows as $row) {
            $label = $this->indicationRepository->getDatalistLabelById($row['indicationId']) ?? (string) $row['indicationId'];
            $total = $row['total'];
            $reason = $hidden['member.'.$row['indicationId']] ?? null;
            $result[] = $reason instanceof CellSuppressionReason ? [
                'indicationId' => $row['indicationId'],
                'label' => $label,
                'total' => $total,
                'withPhysicianShare' => 0.0,
                'resusShare' => 0.0,
                'urgencyEmergencyShare' => 0.0,
                'shareWithinGroup' => 0.0,
                'suppressionLabel' => $this->cellSuppressionLabel->label($reason),
            ] : [
                'indicationId' => $row['indicationId'],
                'label' => $label,
                'total' => $total,
                'withPhysicianShare' => $total > 0 ? round(100 * $row['withPhysician'] / $total, 1) : 0.0,
                'resusShare' => $total > 0 ? round(100 * $row['resus'] / $total, 1) : 0.0,
                'urgencyEmergencyShare' => $total > 0 ? round(100 * $row['urgencyEmergency'] / $total, 1) : 0.0,
                'shareWithinGroup' => $groupTotal > 0 ? round(100 * $total / $groupTotal, 1) : 0.0,
                'suppressionLabel' => null,
            ];
        }

        // The query orders by total only; equal totals would come back in any order.
        usort($result, $this->compareByTotalThenLabel(...));

        return $result;
    }

    /**
     * @param list<array{
     *     indicationId: int,
     *     label: string,
     *     total: int,
     *     withPhysicianShare: float,
     *     resusShare: float,
     *     urgencyEmergencyShare: float,
     *     shareWithinGroup: float,
     *     suppressionLabel: ?string
     * }> $memberRows
     *
     * @return list<array{indicationId: int, label: string, total: int, hidden: bool}>
     */
    public function buildComparePickerRows(IndicationSubject $subject, array $memberRows): array
    {
        $totalsById = [];
        $hiddenById = [];
        foreach ($memberRows as $row) {
            $totalsById[$row['indicationId']] = $row['total'];
            $hiddenById[$row['indicationId']] = null !== $row['suppressionLabel'];
        }

        $rows = [];
        foreach ($subject->indicationIds as $indicationId) {
            $rows[] = [
                'indicationId' => $indicationId,
                'label' => $this->indicationRepository->getDatalistLabelById($indicationId) ?? (string) $indicationId,
                'total' => $totalsById[$indicationId] ?? 0,
                'hidden' => $hiddenById[$indicationId] ?? false,
            ];
        }

        usort($rows, $this->compareByTotalThenLabel(...));

        return $rows;
    }

    /**
     * Highest total first; equal totals by label, then by id, so the order never depends on the database.
     *
     * @param array{indicationId: int, label: string, total: int, ...} $a
     * @param array{indicationId: int, label: string, total: int, ...} $b
     */
    private function compareByTotalThenLabel(array $a, array $b): int
    {
        $byTotal = $b['total'] <=> $a['total'];
        if (0 !== $byTotal) {
            return $byTotal;
        }

        $byLabel = strcmp($a['label'], $b['label']);
        if (0 !== $byLabel) {
            return $byLabel;
        }

        return $a['indicationId'] <=> $b['indicationId'];
    }
}
