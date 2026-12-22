<?php

declare(strict_types=1);

namespace App\Statistics\AnalysisExplorer\Application;

use App\Statistics\AnalysisExplorer\Domain\DataSourceCapabilities;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDataSourceKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisMetricKey;
use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class ExplorerEditChoicePresenter
{
    public function __construct(
        private ExplorerDimensionLabel $dimensionLabels,
        private ExplorerChoiceGrouper $choiceGrouper,
        private ExplorerDimensionCatalog $dimensionCatalog,
        private ExplorerMetricCatalog $metricCatalog,
        private ExplorerMetricLabel $metricLabels,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * @param list<string> $dimensions keys of the given capabilities
     *
     * @return array<string, array<string, string>>
     */
    public function groupedDimensionChoices(
        array $dimensions,
        DataSourceCapabilities $capabilities,
        string $locale = 'en',
    ): array {
        return $this->choiceGrouper->groupChoices(
            $dimensions,
            $this->dimensionCatalog->categoryGroupOrderFor($capabilities->dataSourceKey),
            fn (string $dimension): string => isset($capabilities->pluginGroups[$dimension])
                ? $capabilities->pluginGroups[$dimension]->trans($this->translator, $locale)
                : $capabilities->categoryOf($dimension)->labelTranslationKey(),
            fn (string $dimension): string => $this->dimensionLabels->label($dimension, $locale),
            static fn (string $dimension): string => $dimension,
            $locale,
        );
    }

    /**
     * The metric of a plugin measure box plot is one choice per measure, valued with the measure's key and grouped by
     * its plugin (ADR 059).
     *
     * @param list<AnalysisMetricKey>              $metrics
     * @param array<string, TranslatableInterface> $measureGroups the plugin measures, each with the group of its plugin
     *
     * @return array<string, array<string, string>>
     */
    public function groupedMetricChoices(
        array $metrics,
        AnalysisDataSourceKey $dataSourceKey,
        string $locale = 'en',
        array $measureGroups = [],
    ): array {
        $items = [];
        foreach ($metrics as $metric) {
            if (AnalysisMetricKey::MeasureDistribution !== $metric) {
                $items[] = $metric;
                continue;
            }
            foreach (array_keys($measureGroups) as $measureKey) {
                $items[] = (string) $measureKey;
            }
        }

        return $this->choiceGrouper->groupChoices(
            $items,
            $this->metricCatalog->metricGroupOrderFor($dataSourceKey),
            fn (AnalysisMetricKey|string $item): string => \is_string($item)
                ? $measureGroups[$item]->trans($this->translator, $locale)
                : $item->explorerGroupTranslationKey(),
            fn (AnalysisMetricKey|string $item): string => \is_string($item)
                ? $this->metricLabels->label(AnalysisMetricKey::MeasureDistribution, $item, $locale)
                : $this->metricLabels->label($item),
            static fn (AnalysisMetricKey|string $item): string => \is_string($item) ? $item : $item->value,
            $locale,
        );
    }
}
