<?php

declare(strict_types=1);

namespace App\Statistics\AnalysisExplorer\Domain;

use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisAxisRef;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDataSourceKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDimensionGrain;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDimensionKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisMetricKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisShape;
use App\Statistics\AnalysisExplorer\Domain\Enum\ChartPresentationType;
use App\Statistics\AnalysisExplorer\Domain\Enum\ExplorerDimensionCategory;
use App\Statistics\AnalysisExplorer\Domain\Enum\ExplorerHospitalPopulationMode;
use Symfony\Contracts\Translation\TranslatableInterface;

final readonly class DataSourceCapabilities
{
    /**
     * @param list<string>                                        $dimensions          dimension keys, in the order of the catalog
     * @param array<string, ExplorerDimensionCategory>            $dimensionCategories the group of each core dimension in the choice lists
     * @param array<string, TranslatableInterface>                $pluginGroups        the group of each plugin dimension, named after its plugin record (ADR 059)
     * @param array<string, TranslatableInterface>                $measureGroups       the plugin measures for the box plot, each with the group of its plugin
     * @param array<string, array<string, TranslatableInterface>> $pluginBuckets       the filter values of each plugin dimension, bucket key to label
     * @param list<AnalysisMetricKey>                             $primaryMetrics
     * @param list<AnalysisMetricKey>                             $metrics
     * @param list<AnalysisDimensionGrain>                        $timeGrains
     * @param list<ChartPresentationType>                         $chartTypes
     */
    public function __construct(
        public AnalysisDataSourceKey $dataSourceKey,
        public array $dimensions,
        public array $primaryMetrics,
        public array $metrics,
        public array $timeGrains,
        public array $chartTypes,
        public string $defaultDimension,
        public AnalysisMetricKey $defaultMetric,
        public AnalysisDimensionGrain $defaultTimeGrain,
        public ChartPresentationType $defaultChartType,
        public array $dimensionCategories,
        public array $pluginGroups = [],
        public array $measureGroups = [],
        public array $pluginBuckets = [],
    ) {
    }

    /**
     * The capabilities with core dimensions and metrics only, for the assistant (#2845).
     */
    public function withoutPluginDimensions(): self
    {
        return new self(
            dataSourceKey: $this->dataSourceKey,
            dimensions: array_values(array_filter($this->dimensions, fn (string $dimension): bool => !isset($this->pluginGroups[$dimension]))),
            primaryMetrics: array_values(array_filter($this->primaryMetrics, static fn (AnalysisMetricKey $metric): bool => AnalysisMetricKey::MeasureDistribution !== $metric)),
            metrics: $this->metrics,
            timeGrains: $this->timeGrains,
            chartTypes: $this->chartTypes,
            defaultDimension: $this->defaultDimension,
            defaultMetric: $this->defaultMetric,
            defaultTimeGrain: $this->defaultTimeGrain,
            defaultChartType: $this->defaultChartType,
            dimensionCategories: $this->dimensionCategories,
        );
    }

    public function supportsMeasure(?string $measureKey): bool
    {
        return null !== $measureKey && isset($this->measureGroups[$measureKey]);
    }

    /**
     * The metric of a value of the metric choice list: the key of a plugin measure stands for its box plot (ADR 059).
     * The measure metric without a measure is no choice.
     */
    public function metricForChoice(string $value): ?AnalysisMetricKey
    {
        if ($this->supportsMeasure($value)) {
            return AnalysisMetricKey::MeasureDistribution;
        }

        $metric = AnalysisMetricKey::tryFrom($value);

        return AnalysisMetricKey::MeasureDistribution === $metric ? null : $metric;
    }

    public function categoryOf(string $dimension): ExplorerDimensionCategory
    {
        return $this->dimensionCategories[$dimension]
            ?? throw new \LogicException(sprintf('Dimension "%s" has no category in the %s capabilities.', $dimension, $this->dataSourceKey->value));
    }

    /**
     * @return list<AnalysisDimensionGrain>
     */
    public function timeGrainsFor(string $dimension): array
    {
        if (AnalysisDimensionKey::Time->value === $dimension) {
            return $this->timeGrains;
        }

        return [AnalysisDimensionGrain::Total];
    }

    /**
     * @return list<ChartPresentationType>
     */
    public function chartTypesFor(AnalysisViewConfig $config): array
    {
        if ($config->visualMetricKey->isDistributionProfile()) {
            return [ChartPresentationType::BoxPlot];
        }

        if ($this->usesMultiSeriesChart($config)) {
            return [
                ChartPresentationType::GroupedBar,
                ChartPresentationType::StackedBar,
                ChartPresentationType::Line,
                ChartPresentationType::Heatmap,
            ];
        }

        return [ChartPresentationType::Bar, ChartPresentationType::Line];
    }

    public function defaultChartTypeFor(AnalysisViewConfig $config): ChartPresentationType
    {
        if ($config->visualMetricKey->isDistributionProfile()) {
            return ChartPresentationType::BoxPlot;
        }

        return match (AnalysisShape::fromConfig($config)) {
            AnalysisShape::Matrix => ChartPresentationType::GroupedBar,
            AnalysisShape::TimeSeries => $this->usesMultiSeriesChart($config)
                ? ChartPresentationType::GroupedBar
                : ChartPresentationType::Bar,
            // A breakdown with a series but no column axis (the reference comparison, #1346) needs a multi-series chart.
            AnalysisShape::Distribution => $this->usesMultiSeriesChart($config)
                ? ChartPresentationType::GroupedBar
                : ChartPresentationType::Bar,
        };
    }

    public function supports(AnalysisViewConfig $config): bool
    {
        if (!$this->supportsAxis($config->rowAxis)) {
            return false;
        }

        if ($config->columnAxis instanceof AnalysisAxisRef && !$this->supportsColumnAxis($config->rowAxis, $config->columnAxis)) {
            return false;
        }

        foreach ($config->metricKeys as $metricKey) {
            if (!\in_array($metricKey, $this->metrics, true)) {
                return false;
            }
        }

        if (!\in_array($config->visualMetricKey, $config->metricKeys, true)) {
            return false;
        }

        if (!\in_array($config->visualMetricKey, $this->primaryMetrics, true)) {
            return false;
        }

        if (AnalysisMetricKey::MeasureDistribution === $config->visualMetricKey && !$this->supportsMeasure($config->measureKey)) {
            return false;
        }

        return \in_array($config->presentation->chartType, $this->chartTypesFor($config), true);
    }

    public function usesMultiSeriesChart(AnalysisViewConfig $config): bool
    {
        if ($config->hasColumnAxis() || $config->hasReferenceComparison()) {
            return true;
        }

        return AnalysisDataSourceKey::Hospitals === $config->dataSourceKey
            && ExplorerHospitalPopulationMode::Compare === $config->hospitalPopulationMode;
    }

    public function supportsAxis(AnalysisAxisRef $axis): bool
    {
        if (!\in_array($axis->dimensionKey, $this->dimensions, true)) {
            return false;
        }

        $grain = $axis->resolvedGrain();

        if ($axis->isTemporalPrimary() && AnalysisDimensionGrain::Total === $grain) {
            return true;
        }

        return \in_array($grain, $this->timeGrainsFor($axis->dimensionKey), true);
    }

    public function supportsColumnAxis(AnalysisAxisRef $rowAxis, AnalysisAxisRef $columnAxis): bool
    {
        if ($rowAxis->dimensionKey === $columnAxis->dimensionKey) {
            return false;
        }

        return $this->supportsAxis($columnAxis);
    }

    /**
     * @return list<string>
     */
    public function columnDimensionsFor(AnalysisAxisRef $rowAxis): array
    {
        $options = [];
        foreach ($this->dimensions as $dimension) {
            if ($dimension === $rowAxis->dimensionKey) {
                continue;
            }

            $candidate = new AnalysisAxisRef(
                $dimension,
                AnalysisDimensionKey::Time->value === $dimension ? $this->defaultTimeGrain : AnalysisDimensionGrain::Total,
            );

            if ($this->supportsColumnAxis($rowAxis, $candidate)) {
                $options[] = $dimension;
            }
        }

        return $options;
    }
}
