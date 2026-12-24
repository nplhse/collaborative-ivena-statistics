<?php

declare(strict_types=1);

namespace App\Statistics\AnalysisExplorer\Application;

use App\Statistics\AnalysisExplorer\Domain\AnalysisViewConfig;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisAxisRef;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDataSourceKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDimensionGrain;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisMetricKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisShape;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class ExplorerTitleFactory
{
    public function __construct(
        private ExplorerDimensionLabel $dimensionLabels,
        private ExplorerMetricLabel $metricLabels,
        private TranslatorInterface $translator,
    ) {
    }

    public function titleForAxes(
        AnalysisAxisRef $rowAxis,
        ?AnalysisAxisRef $columnAxis,
        AnalysisDataSourceKey $dataSource,
        AnalysisMetricKey $metricKey,
        ?string $measureKey = null,
    ): string {
        $subject = match (true) {
            !$metricKey->isCaseCount() => 'metric',
            AnalysisDataSourceKey::Hospitals === $dataSource => 'hospitals',
            default => 'allocations',
        };
        $metric = 'metric' === $subject ? ['metric' => $this->metricLabels->label($metricKey, $measureKey)] : [];

        if (!$columnAxis instanceof AnalysisAxisRef) {
            if ($rowAxis->isTemporalPrimary()) {
                return $this->translator->trans('stats.analysis_explorer.'.$subject.'_over_time', $metric, 'statistics');
            }

            return $this->translator->trans('stats.analysis_explorer.'.$subject.'_by_dimension', [
                ...$metric,
                'dimension' => $this->dimensionLabel($rowAxis->dimensionKey),
            ], 'statistics');
        }

        if ($rowAxis->isTemporalPrimary()) {
            return $this->translator->trans('stats.analysis_explorer.'.$subject.'_by_dimension_over_time', [
                ...$metric,
                'dimension' => $this->dimensionLabel($columnAxis->dimensionKey),
            ], 'statistics');
        }

        if ($columnAxis->isTemporalPrimary()) {
            return $this->translator->trans('stats.analysis_explorer.'.$subject.'_by_dimension_by_temporal', [
                ...$metric,
                'dimension' => $this->dimensionLabel($rowAxis->dimensionKey),
                'temporal' => $this->temporalLabel($columnAxis->resolvedGrain()),
            ], 'statistics');
        }

        return $this->translator->trans('stats.analysis_explorer.'.$subject.'_cross_tab', [
            ...$metric,
            'rows' => $this->dimensionLabel($rowAxis->dimensionKey),
            'columns' => $this->dimensionLabel($columnAxis->dimensionKey),
        ], 'statistics');
    }

    public function titleForConfig(AnalysisViewConfig $config): string
    {
        return match (AnalysisShape::fromConfig($config)) {
            AnalysisShape::TimeSeries,
            AnalysisShape::Distribution,
            AnalysisShape::Matrix => $this->titleForAxes(
                $config->rowAxis,
                $config->columnAxis,
                $config->dataSourceKey,
                $config->visualMetricKey,
                $config->measureKey,
            ),
        };
    }

    private function dimensionLabel(string $dimensionKey): string
    {
        return $this->dimensionLabels->label($dimensionKey);
    }

    private function temporalLabel(AnalysisDimensionGrain $grain): string
    {
        return match ($grain) {
            AnalysisDimensionGrain::Year => $this->translator->trans('stats.analysis_explorer.dimension.year', [], 'statistics'),
            AnalysisDimensionGrain::Quarter => $this->translator->trans('stats.analysis_explorer.dimension.quarter', [], 'statistics'),
            AnalysisDimensionGrain::Week => $this->translator->trans('stats.analysis_explorer.dimension.week', [], 'statistics'),
            AnalysisDimensionGrain::Day => $this->translator->trans('stats.analysis_explorer.dimension.day', [], 'statistics'),
            default => $this->translator->trans('stats.analysis_explorer.dimension.month', [], 'statistics'),
        };
    }
}
