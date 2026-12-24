<?php

declare(strict_types=1);

namespace App\Statistics\AnalysisExplorer\Application;

use App\Statistics\AnalysisExplorer\Domain\AnalysisViewConfig;
use App\Statistics\AnalysisExplorer\Domain\DataSourceCapabilities;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisMetricKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\ChartPresentationType;
use App\User\Domain\Entity\User;
use Symfony\Bundle\SecurityBundle\Security;

final readonly class AnalysisViewConfigNormalizer
{
    public function __construct(
        private DataSourceCapabilitiesRegistry $capabilitiesRegistry,
        private ExplorerTitleFactory $titleFactory,
        private AnalysisAxisResolver $axisResolver,
        private ExplorerConfigPreviewFactory $previewFactory,
        private ExplorerMetricCapabilityPolicy $metricCapabilityPolicy,
        private ExplorerAnalysisFilterPolicy $analysisFilterPolicy,
        private Security $security,
    ) {
    }

    public function normalize(AnalysisViewConfig $config): AnalysisViewConfig
    {
        $capabilities = $this->capabilitiesFor($config);
        // A measure box plot needs a measure the viewer may use (ADR 059); otherwise the view falls back to the default metric.
        $measureUsable = AnalysisMetricKey::MeasureDistribution !== $config->visualMetricKey || $capabilities->supportsMeasure($config->measureKey);
        $requestedDistributionProfile = $config->visualMetricKey->isDistributionProfile() && $measureUsable
            ? $config->visualMetricKey
            : null;

        $rowAxis = $this->axisResolver->resolve($config->rowAxis, $capabilities, $config->statisticsFilter->period);
        if (!$capabilities->supportsAxis($rowAxis)) {
            $rowAxis = 'hospitals' === $config->dataSourceKey->value
                ? \App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisAxisRef::breakdown($capabilities->defaultDimension)
                : \App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisAxisRef::time($capabilities->defaultTimeGrain);
        }

        $columnAxis = $config->columnAxis;
        if ($columnAxis instanceof \App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisAxisRef) {
            $columnAxis = $this->axisResolver->resolve($columnAxis, $capabilities, $config->statisticsFilter->period);
            if (!$capabilities->supportsColumnAxis($rowAxis, $columnAxis)) {
                $columnAxis = null;
            }
        }

        $visualMetricKey = $measureUsable && \in_array($config->visualMetricKey, $capabilities->primaryMetrics, true)
            ? $config->visualMetricKey
            : $capabilities->defaultMetric;

        $previewConfig = $this->previewFactory->fromConfig(
            $capabilities,
            $rowAxis,
            $columnAxis,
            $visualMetricKey,
            $config,
        );

        $metricKeys = $this->metricCapabilityPolicy->normalizeMetricKeys($previewConfig->metricKeys, $previewConfig);
        if (!\in_array($visualMetricKey, $metricKeys, true)) {
            $visualMetricKey = $metricKeys[0];
        }

        $previewConfig = $previewConfig->withMetrics($metricKeys, $visualMetricKey);

        if ($requestedDistributionProfile instanceof AnalysisMetricKey) {
            $visualMetricKey = $requestedDistributionProfile;
            $metricKeys = [$requestedDistributionProfile];
            $chartType = ChartPresentationType::BoxPlot;
        } elseif ($visualMetricKey->isDistributionProfile()) {
            $metricKeys = [$visualMetricKey];
            $chartType = ChartPresentationType::BoxPlot;
        } else {
            $allowedChartTypes = $capabilities->chartTypesFor($previewConfig);
            $chartType = \in_array($config->presentation->chartType, $allowedChartTypes, true)
                ? $config->presentation->chartType
                : $capabilities->defaultChartTypeFor($previewConfig);
        }

        $tableLayout = $config->presentation->tableLayout;
        $comparableMetricCount = \count(array_filter(
            $metricKeys,
            static fn (AnalysisMetricKey $metricKey): bool => !$metricKey->isShareDisplay(),
        ));
        if ($visualMetricKey->isDistributionProfile() || $requestedDistributionProfile instanceof AnalysisMetricKey) {
            $tableLayout = \App\Statistics\AnalysisExplorer\Domain\Enum\TableLayout::Flat;
        } elseif (!$columnAxis instanceof \App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisAxisRef && \App\Statistics\AnalysisExplorer\Domain\Enum\TableLayout::Flat !== $tableLayout) {
            $tableLayout = \App\Statistics\AnalysisExplorer\Domain\Enum\TableLayout::Flat;
        } elseif (
            $columnAxis instanceof \App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisAxisRef
            && \App\Statistics\AnalysisExplorer\Domain\Enum\TableLayout::MatrixMetricsAsRows === $tableLayout
            && $comparableMetricCount < 2
        ) {
            $tableLayout = \App\Statistics\AnalysisExplorer\Domain\Enum\TableLayout::Matrix;
        }

        return new AnalysisViewConfig(
            dataSourceKey: $capabilities->dataSourceKey,
            metricKeys: $metricKeys,
            visualMetricKey: $visualMetricKey,
            rowAxis: $rowAxis,
            columnAxis: $columnAxis,
            statisticsFilter: $config->statisticsFilter,
            presentation: new \App\Statistics\AnalysisExplorer\Domain\PresentationConfig(
                chartType: $chartType,
                tableLayout: $tableLayout,
                chartRowLimit: $config->presentation->chartRowLimit,
            ),
            title: $this->titleFactory->titleForAxes($rowAxis, $columnAxis, $capabilities->dataSourceKey, $visualMetricKey, $config->measureKey),
            hospitalPopulationMode: $config->hospitalPopulationMode,
            filters: $this->analysisFilterPolicy->sanitizeForConfig($config, $config->filters, $capabilities),
            referenceHospitalIds: $config->referenceHospitalIds,
            measureKey: AnalysisMetricKey::MeasureDistribution === $visualMetricKey ? $config->measureKey : null,
        );
    }

    /**
     * @return list<string>
     */
    public function diffWarnings(AnalysisViewConfig $original, AnalysisViewConfig $normalized): array
    {
        $warnings = [];

        if ($original->rowAxis->dimensionKey !== $normalized->rowAxis->dimensionKey
            || $original->rowAxis->resolvedGrain() !== $normalized->rowAxis->resolvedGrain()) {
            $warnings[] = 'rows';
        }

        $originalColumn = $original->columnAxis?->dimensionKey;
        $normalizedColumn = $normalized->columnAxis?->dimensionKey;
        if ($originalColumn !== $normalizedColumn) {
            $warnings[] = 'columns';
        }

        if ($original->visualMetricKey !== $normalized->visualMetricKey) {
            $warnings[] = 'visualMetric';
        }

        return $warnings;
    }

    private function capabilitiesFor(AnalysisViewConfig $config): DataSourceCapabilities
    {
        $user = $this->security->getUser();

        return $this->capabilitiesRegistry->capabilitiesFor(
            $config->dataSourceKey,
            $user instanceof User ? $user : null,
            $config->statisticsFilter,
        );
    }
}
