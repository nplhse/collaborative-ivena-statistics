<?php

declare(strict_types=1);

namespace App\Statistics\AnalysisExplorer\Application;

use App\Statistics\AnalysisExplorer\Application\Contract\DataSourceCapabilitiesProviderInterface;
use App\Statistics\AnalysisExplorer\Domain\AnalysisViewConfig;
use App\Statistics\AnalysisExplorer\Domain\DataSourceCapabilities;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDataSourceKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDimensionGrain;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDimensionKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisMetricKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\ChartPresentationType;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\GenericAnalysis\Application\GenericAnalysisDimensionPolicy;
use App\Statistics\GenericAnalysis\Domain\DTO\AnalysisDimension;
use App\Statistics\GenericAnalysis\Domain\DTO\AnalysisMeasure;
use App\User\Domain\Entity\User;
use Symfony\Contracts\Translation\TranslatableInterface;

final class AllocationsCapabilitiesProvider implements DataSourceCapabilitiesProviderInterface
{
    private ?DataSourceCapabilities $defaultCapabilities = null;

    public function __construct(
        private readonly GenericAnalysisDimensionPolicy $dimensionPolicy,
        private readonly ExplorerMetricCatalog $metricCatalog,
        private readonly ExplorerMetricCapabilityPolicy $metricCapabilityPolicy,
        private readonly ExplorerPluginDimensions $pluginDimensions,
    ) {
    }

    #[\Override]
    public function supports(AnalysisDataSourceKey $dataSourceKey): bool
    {
        return AnalysisDataSourceKey::Allocations === $dataSourceKey;
    }

    /**
     * Every dimension and measure this data source can run, the registered plugin ones included. Which of them a user gets
     * decides {@see self::capabilitiesFor()}.
     */
    public function capabilities(): DataSourceCapabilities
    {
        if ($this->defaultCapabilities instanceof DataSourceCapabilities) {
            return $this->defaultCapabilities;
        }

        $dimensions = array_map(static fn (AnalysisDimensionKey $dimension): string => $dimension->value, AnalysisDimensionKey::allocationsCatalog());
        $pluginGroups = [];
        foreach ($this->pluginDimensions->all() as $dimension) {
            $group = $this->pluginDimensions->groupLabel($dimension->key);
            if ($group instanceof TranslatableInterface) {
                $dimensions[] = $dimension->key;
                $pluginGroups[$dimension->key] = $group;
            }
        }

        return $this->defaultCapabilities = $this->buildCapabilities($dimensions, $pluginGroups, $this->measureGroups($this->pluginDimensions->allMeasures()), $this->buckets($this->pluginDimensions->all()));
    }

    #[\Override]
    public function capabilitiesFor(?User $user, StatisticsFilter $filter): DataSourceCapabilities
    {
        $dimensions = [];
        foreach (AnalysisDimensionKey::allocationsCatalog() as $dimension) {
            if ($dimension->isTemporalPrimary()) {
                $dimensions[] = $dimension->value;
                continue;
            }

            if ($this->dimensionPolicy->isAllowed($dimension->registryKey(), $filter, $user)) {
                $dimensions[] = $dimension->value;
            }
        }

        $pluginGroups = [];
        $allowedDimensions = $this->pluginDimensions->allowedFor($user, $filter);
        foreach ($allowedDimensions as $dimension) {
            $group = $this->pluginDimensions->groupLabel($dimension->key);
            if ($group instanceof TranslatableInterface) {
                $dimensions[] = $dimension->key;
                $pluginGroups[$dimension->key] = $group;
            }
        }

        return $this->buildCapabilities($dimensions, $pluginGroups, $this->measureGroups($this->pluginDimensions->allowedMeasuresFor($user, $filter)), $this->buckets($allowedDimensions));
    }

    /**
     * @return list<AnalysisMetricKey>
     */
    public function metricsForConfig(AnalysisViewConfig $config): array
    {
        return $this->metricCapabilityPolicy->metricsForConfig($config);
    }

    /**
     * @param list<AnalysisDimension> $dimensions
     *
     * @return array<string, array<string, TranslatableInterface>>
     */
    private function buckets(array $dimensions): array
    {
        $buckets = [];
        foreach ($dimensions as $dimension) {
            $buckets[$dimension->key] = $dimension->valueLabelTranslatables;
        }

        return $buckets;
    }

    /**
     * @param list<AnalysisMeasure> $measures
     *
     * @return array<string, TranslatableInterface>
     */
    private function measureGroups(array $measures): array
    {
        $groups = [];
        foreach ($measures as $measure) {
            $group = $this->pluginDimensions->measureGroupLabel($measure->key);
            if ($group instanceof TranslatableInterface) {
                $groups[$measure->key] = $group;
            }
        }

        return $groups;
    }

    /**
     * @param list<string>                                        $dimensions
     * @param array<string, TranslatableInterface>                $pluginGroups
     * @param array<string, TranslatableInterface>                $measureGroups
     * @param array<string, array<string, TranslatableInterface>> $pluginBuckets
     */
    private function buildCapabilities(array $dimensions, array $pluginGroups, array $measureGroups, array $pluginBuckets): DataSourceCapabilities
    {
        $enabledMetrics = $this->metricCatalog->enabledKeysForDataSource(AnalysisDataSourceKey::Allocations);
        $primaryMetrics = AnalysisMetricKey::primaryMetricChoices();
        if ([] !== $measureGroups) {
            $primaryMetrics[] = AnalysisMetricKey::MeasureDistribution;
        }

        return new DataSourceCapabilities(
            dataSourceKey: AnalysisDataSourceKey::Allocations,
            dimensions: $dimensions,
            primaryMetrics: $primaryMetrics,
            metrics: $enabledMetrics,
            timeGrains: [
                AnalysisDimensionGrain::Day,
                AnalysisDimensionGrain::CalendarWeek,
                AnalysisDimensionGrain::CalendarMonth,
                AnalysisDimensionGrain::CalendarQuarter,
                AnalysisDimensionGrain::Year,
                AnalysisDimensionGrain::Week,
                AnalysisDimensionGrain::Month,
                AnalysisDimensionGrain::Quarter,
            ],
            chartTypes: [
                ChartPresentationType::Bar,
                ChartPresentationType::Line,
                ChartPresentationType::GroupedBar,
                ChartPresentationType::StackedBar,
                ChartPresentationType::Heatmap,
            ],
            defaultDimension: AnalysisDimensionKey::Time->value,
            defaultMetric: AnalysisMetricKey::AllocationCount,
            defaultTimeGrain: AnalysisDimensionGrain::CalendarMonth,
            defaultChartType: ChartPresentationType::Bar,
            dimensionCategories: AnalysisDimensionKey::explorerCategories(AnalysisDataSourceKey::Allocations),
            pluginGroups: $pluginGroups,
            measureGroups: $measureGroups,
            pluginBuckets: $pluginBuckets,
        );
    }
}
