<?php

declare(strict_types=1);

namespace App\Statistics\AnalysisExplorer\Application;

use App\Statistics\AnalysisExplorer\Domain\AnalysisViewConfig;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisAxisRef;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDataSourceKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDimensionGrain;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisMetricKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\ChartPresentationType;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class ExplorerDescriptionFactory
{
    public function __construct(
        private ExplorerDimensionLabel $dimensionLabels,
        private ExplorerMetricLabel $metricLabels,
        private TranslatorInterface $translator,
    ) {
    }

    public function descriptionForConfig(AnalysisViewConfig $config): string
    {
        return $this->descriptionForAxes(
            $config->rowAxis,
            $config->columnAxis,
            $config->presentation->chartType,
            $config->dataSourceKey,
            $config->visualMetricKey,
            $config->measureKey,
        );
    }

    public function descriptionForAxes(
        AnalysisAxisRef $rowAxis,
        ?AnalysisAxisRef $columnAxis,
        ChartPresentationType $chartType,
        AnalysisDataSourceKey $dataSource,
        AnalysisMetricKey $metricKey,
        ?string $measureKey = null,
    ): string {
        if (!$metricKey->isCaseCount()) {
            return $this->metricDescription($rowAxis, $columnAxis, $chartType, $this->metricLabels->label($metricKey, $measureKey));
        }

        // The hospitals catalog has no temporal dimension, so its analyses are always a breakdown (#2153).
        if (AnalysisDataSourceKey::Hospitals === $dataSource) {
            return $this->translator->trans('stats.analysis_explorer.description.hospitals_breakdown_total', [
                'dimension' => $this->dimensionLabel($rowAxis->dimensionKey),
            ], 'statistics');
        }

        if (!$columnAxis instanceof AnalysisAxisRef && $rowAxis->isTemporalPrimary()) {
            return $this->translator->trans('stats.analysis_explorer.description.temporal_primary', [
                'grain' => $this->grainLabel($rowAxis->resolvedGrain()),
            ], 'statistics');
        }

        if ($columnAxis instanceof AnalysisAxisRef && $rowAxis->isTemporalPrimary()) {
            return $this->translator->trans('stats.analysis_explorer.description.breakdown_over_time', [
                'dimension' => $this->dimensionLabel($columnAxis->dimensionKey),
                'grain' => $this->grainLabel($rowAxis->resolvedGrain()),
                'chart' => $this->chartLabel($chartType),
            ], 'statistics');
        }

        if ($columnAxis instanceof AnalysisAxisRef && $columnAxis->isTemporalPrimary()) {
            return $this->translator->trans('stats.analysis_explorer.description.breakdown_by_temporal', [
                'dimension' => $this->dimensionLabel($rowAxis->dimensionKey),
                'temporal' => $this->grainNoun($columnAxis->resolvedGrain()),
            ], 'statistics');
        }

        return $this->translator->trans('stats.analysis_explorer.description.breakdown_total', [
            'dimension' => $this->dimensionLabel($rowAxis->dimensionKey),
        ], 'statistics');
    }

    private function metricDescription(
        AnalysisAxisRef $rowAxis,
        ?AnalysisAxisRef $columnAxis,
        ChartPresentationType $chartType,
        string $metric,
    ): string {
        if ($rowAxis->isTemporalPrimary()) {
            $grain = $this->grainAdverb($rowAxis->resolvedGrain());
            if (!$columnAxis instanceof AnalysisAxisRef) {
                return $this->translator->trans('stats.analysis_explorer.description.metric_temporal_primary', [
                    'metric' => $metric,
                    'grain' => $grain,
                ], 'statistics');
            }

            return $this->translator->trans('stats.analysis_explorer.description.metric_breakdown_over_time', [
                'metric' => $metric,
                'dimension' => $this->dimensionLabel($columnAxis->dimensionKey),
                'grain' => $grain,
                'chart' => $this->chartLabel($chartType),
            ], 'statistics');
        }

        if ($columnAxis instanceof AnalysisAxisRef && $columnAxis->isTemporalPrimary()) {
            return $this->translator->trans('stats.analysis_explorer.description.metric_breakdown_by_temporal', [
                'metric' => $metric,
                'dimension' => $this->dimensionLabel($rowAxis->dimensionKey),
                'grain' => $this->grainAdverb($columnAxis->resolvedGrain()),
            ], 'statistics');
        }

        return $this->translator->trans('stats.analysis_explorer.description.metric_breakdown_total', [
            'metric' => $metric,
            'dimension' => $this->dimensionLabel($rowAxis->dimensionKey),
        ], 'statistics');
    }

    private function dimensionLabel(string $dimensionKey): string
    {
        return $this->dimensionLabels->inlineLabel($dimensionKey);
    }

    /**
     * The adjective before the counts ("Monthly allocation counts").
     */
    private function grainLabel(AnalysisDimensionGrain $grain): string
    {
        return $this->translator->trans('stats.analysis_explorer.description.grain.'.$grain->value, [], 'statistics');
    }

    private function grainNoun(AnalysisDimensionGrain $grain): string
    {
        return $this->translator->trans(
            AnalysisDimensionGrain::Total === $grain
                ? 'stats.analysis_explorer.grain.total'
                : 'stats.analysis_explorer.dimension.'.$grain->value,
            [],
            'statistics',
        );
    }

    private function grainAdverb(AnalysisDimensionGrain $grain): string
    {
        return $this->translator->trans('stats.analysis_explorer.summary.grain.'.$grain->value, [], 'statistics');
    }

    private function chartLabel(ChartPresentationType $chartType): string
    {
        return $this->translator->trans('stats.analysis_explorer.chart.'.$chartType->value, [], 'statistics');
    }
}
