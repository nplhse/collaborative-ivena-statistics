<?php

declare(strict_types=1);

namespace App\Statistics\AnalysisExplorer\Application;

use App\Statistics\AnalysisExplorer\Domain\AnalysisViewConfig;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisAxisRef;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDataSourceKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDimensionGrain;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDimensionKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\ChartPresentationType;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class ExplorerDescriptionFactory
{
    public function __construct(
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
        );
    }

    public function descriptionForAxes(
        AnalysisAxisRef $rowAxis,
        ?AnalysisAxisRef $columnAxis,
        ChartPresentationType $chartType,
        AnalysisDataSourceKey $dataSource = AnalysisDataSourceKey::Allocations,
    ): string {
        // The hospitals catalog has no temporal dimension, so its analyses are always a breakdown (#2153).
        if (AnalysisDataSourceKey::Hospitals === $dataSource) {
            return $this->translator->trans('stats.analysis_explorer.description.hospitals_breakdown_total', [
                'dimension' => $this->dimensionLabel($rowAxis->dimensionKey),
            ], 'statistics');
        }

        if (!$columnAxis instanceof AnalysisAxisRef && $rowAxis->dimensionKey->isTemporalPrimary()) {
            return $this->translator->trans('stats.analysis_explorer.description.temporal_primary', [
                'grain' => $this->grainLabel($rowAxis->resolvedGrain()),
            ], 'statistics');
        }

        if ($columnAxis instanceof AnalysisAxisRef && $rowAxis->dimensionKey->isTemporalPrimary()) {
            return $this->translator->trans('stats.analysis_explorer.description.breakdown_over_time', [
                'dimension' => $this->dimensionLabel($columnAxis->dimensionKey),
                'grain' => $this->grainLabel($rowAxis->resolvedGrain()),
                'chart' => $this->chartLabel($chartType),
            ], 'statistics');
        }

        if ($columnAxis instanceof AnalysisAxisRef && $columnAxis->dimensionKey->isTemporalPrimary()) {
            return $this->translator->trans('stats.analysis_explorer.description.breakdown_by_temporal', [
                'dimension' => $this->dimensionLabel($rowAxis->dimensionKey),
                'temporal' => $this->grainLabel($columnAxis->resolvedGrain()),
            ], 'statistics');
        }

        return $this->translator->trans('stats.analysis_explorer.description.breakdown_total', [
            'dimension' => $this->dimensionLabel($rowAxis->dimensionKey),
        ], 'statistics');
    }

    private function dimensionLabel(AnalysisDimensionKey $dimensionKey): string
    {
        return $this->translator->trans('stats.analysis_explorer.dimension_inline.'.$dimensionKey->value, [], 'statistics');
    }

    private function grainLabel(AnalysisDimensionGrain $grain): string
    {
        return match ($grain) {
            AnalysisDimensionGrain::Month => $this->translator->trans('stats.analysis_explorer.description.grain.month', [], 'statistics'),
            AnalysisDimensionGrain::Year => $this->translator->trans('stats.analysis_explorer.description.grain.year', [], 'statistics'),
            AnalysisDimensionGrain::Quarter => $this->translator->trans('stats.analysis_explorer.dimension.quarter', [], 'statistics'),
            AnalysisDimensionGrain::Week => $this->translator->trans('stats.analysis_explorer.dimension.week', [], 'statistics'),
            AnalysisDimensionGrain::Day => $this->translator->trans('stats.analysis_explorer.description.grain.day', [], 'statistics'),
            AnalysisDimensionGrain::Total => $this->translator->trans('stats.analysis_explorer.grain.total', [], 'statistics'),
        };
    }

    private function chartLabel(ChartPresentationType $chartType): string
    {
        return $this->translator->trans('stats.analysis_explorer.chart.'.$chartType->value, [], 'statistics');
    }
}
