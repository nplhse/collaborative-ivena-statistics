<?php

declare(strict_types=1);

namespace App\Statistics\Benchmarking\UI\Http\Controller;

use App\Statistics\Benchmarking\Application\DTO\BenchmarkDistribution;
use App\Statistics\Benchmarking\Application\DTO\BenchmarkHeatmapData;
use App\Statistics\Benchmarking\Application\DTO\BenchmarkReport;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class BenchmarkChartPayloadFactory
{
    public function __construct(
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function create(BenchmarkReport $report): array
    {
        return [
            'ageGroups' => $this->distributionPayload($report->ageGroups),
            'transportTimes' => $this->distributionPayload($report->transportTimes),
            'heatmapDayTime' => $this->heatmapPayload($report->dayTimeCaseDistribution),
            'heatmapShift' => $this->heatmapPayload($report->shiftCaseDistribution),
        ];
    }

    /**
     * @return array{
     *     rowLabels: list<string>,
     *     columnLabels: list<string>,
     *     matrix: list<list<float|null>>,
     *     primaryShares: list<list<float|null>>,
     *     comparisonShares: list<list<float|null>>,
     *     maxAbsDelta: float,
     *     primarySuppressedLabels: list<list<string|null>>,
     *     comparisonSuppressedLabels: list<list<string|null>>
     * }
     */
    private function heatmapPayload(BenchmarkHeatmapData $heatmap): array
    {
        return [
            'rowLabels' => $heatmap->rowLabels,
            'columnLabels' => $heatmap->columnLabels,
            'matrix' => $heatmap->deltaMatrix,
            'primaryShares' => $heatmap->primaryShareMatrix,
            'comparisonShares' => $heatmap->comparisonShareMatrix,
            'maxAbsDelta' => $heatmap->maxAbsDelta,
            // #1858: text of hidden cells for the tooltip; their shares and delta are null.
            'primarySuppressedLabels' => $heatmap->primarySuppressedLabels,
            'comparisonSuppressedLabels' => $heatmap->comparisonSuppressedLabels,
        ];
    }

    /**
     * @return array{labels: list<string>, primary: list<float|null>, comparison: list<float|null>, primarySuppressed: list<string|null>, comparisonSuppressed: list<string|null>}
     */
    private function distributionPayload(BenchmarkDistribution $distribution): array
    {
        $labels = [];
        $primary = [];
        $comparison = [];
        $primarySuppressed = [];
        $comparisonSuppressed = [];

        foreach ($distribution->buckets as $bucket) {
            $labels[] = $this->translateDistributionLabel($bucket->label);
            // #1858: a hidden side has no bar; the tooltip shows its text.
            // A hidden cell (#1858) and a side without cases (#1788) have no bar.
            $primary[] = null === $bucket->primarySuppressionLabel && null !== $bucket->primaryShare ? round($bucket->primaryShare, 1) : null;
            $comparison[] = null === $bucket->comparisonSuppressionLabel && null !== $bucket->comparisonShare ? round($bucket->comparisonShare, 1) : null;
            $primarySuppressed[] = $bucket->primarySuppressionLabel;
            $comparisonSuppressed[] = $bucket->comparisonSuppressionLabel;
        }

        return [
            'labels' => $labels,
            'primary' => $primary,
            'comparison' => $comparison,
            'primarySuppressed' => $primarySuppressed,
            'comparisonSuppressed' => $comparisonSuppressed,
        ];
    }

    private function translateDistributionLabel(string $label): string
    {
        if (str_starts_with($label, 'stats.') || str_starts_with($label, 'statistics.')) {
            return $this->translator->trans($label, [], 'statistics');
        }

        if (str_starts_with($label, 'field.') || str_starts_with($label, 'label.')) {
            return $this->translator->trans($label, [], 'messages');
        }

        return $label;
    }
}
