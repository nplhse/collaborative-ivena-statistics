<?php

declare(strict_types=1);

namespace App\Statistics\ClosedDepartmentAssignments\UI\Http\Controller;

use App\Statistics\ClosedDepartmentAssignments\Application\DTO\ClosedDepartmentDistributionRow;
use App\Statistics\ClosedDepartmentAssignments\Application\DTO\ClosedDepartmentHeatmapData;
use App\Statistics\ClosedDepartmentAssignments\Application\DTO\ClosedDepartmentTimeSeries;
use App\Statistics\ClosedDepartmentAssignments\Application\DTO\ClosedDepartmentTransportStats;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @phpstan-type ChartPayload array<string, mixed>
 */
final readonly class ClosedDepartmentChartPayloadFactory
{
    public function __construct(
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * @return ChartPayload
     */
    public function createSummary(ClosedDepartmentTimeSeries $timeSeries, ClosedDepartmentHeatmapData $heatmap): array
    {
        return [
            'timeSeries' => $this->timeSeriesPayload($timeSeries),
            'heatmap' => $this->heatmapPayload($heatmap),
        ];
    }

    /**
     * @return ChartPayload
     */
    public function createTransport(ClosedDepartmentTransportStats $transport): array
    {
        return [
            'transport' => $this->groupedTransportPayload($transport),
        ];
    }

    /**
     * @return array{labels: list<string>, counts: list<int|null>, shares: list<?float>, suppressedLabels: list<string|null>, levels: list<string>}
     */
    private function timeSeriesPayload(ClosedDepartmentTimeSeries $series): array
    {
        return [
            'labels' => $series->labels,
            'counts' => $series->counts,
            'shares' => $series->shares,
            // #1858: text of hidden points; their count and share are null.
            'suppressedLabels' => $series->suppressedLabels,
            // #2997: data level of each point; a missing point has no count and no share.
            'levels' => $series->levels,
        ];
    }

    /**
     * @return array{rowLabels: list<string>, columnLabels: list<string>, matrix: list<list<int|null>>, suppressedLabels: list<list<string|null>>}
     */
    private function heatmapPayload(ClosedDepartmentHeatmapData $heatmap): array
    {
        return [
            'rowLabels' => $heatmap->rowLabels,
            'columnLabels' => $heatmap->columnLabels,
            'matrix' => $heatmap->matrix,
            'suppressedLabels' => $heatmap->suppressedLabels,
        ];
    }

    /**
     * @return array{
     *     labels: list<string>,
     *     closedShares: list<float|null>,
     *     totalShares: list<float|null>,
     *     closedSuppressedLabels: list<string|null>,
     *     totalSuppressedLabels: list<string|null>,
     *     closedLabel: string,
     *     totalLabel: string
     * }
     */
    private function groupedTransportPayload(ClosedDepartmentTransportStats $transport): array
    {
        return [
            'labels' => array_map(
                fn (ClosedDepartmentDistributionRow $row): string => $this->translator->trans(
                    $row->labelTranslationKey,
                    [],
                    'statistics',
                ),
                $transport->closedBuckets,
            ),
            // #2966: a hidden bucket carries null and, in a parallel list, its text.
            'closedShares' => array_map(
                static fn (ClosedDepartmentDistributionRow $row): ?float => null === $row->suppressionLabel ? $row->percent ?? 0.0 : null,
                $transport->closedBuckets,
            ),
            'totalShares' => array_map(
                static fn (ClosedDepartmentDistributionRow $row): ?float => null === $row->suppressionLabel ? $row->percent ?? 0.0 : null,
                $transport->totalBuckets,
            ),
            'closedSuppressedLabels' => array_map(
                static fn (ClosedDepartmentDistributionRow $row): ?string => $row->suppressionLabel,
                $transport->closedBuckets,
            ),
            'totalSuppressedLabels' => array_map(
                static fn (ClosedDepartmentDistributionRow $row): ?string => $row->suppressionLabel,
                $transport->totalBuckets,
            ),
            'closedLabel' => $this->translator->trans('stats.closed_department.compare.closed', [], 'statistics'),
            'totalLabel' => $this->translator->trans('stats.closed_department.compare.total', [], 'statistics'),
        ];
    }
}
