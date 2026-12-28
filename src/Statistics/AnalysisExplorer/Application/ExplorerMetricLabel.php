<?php

declare(strict_types=1);

namespace App\Statistics\AnalysisExplorer\Application;

use App\Statistics\AnalysisExplorer\Domain\DTO\ExplorerMetricProfileDefinition;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisMetricKey;
use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The label of a metric in the Analysis Explorer. The box plot of a plugin measure (ADR 059) is named after the label
 * the plugin gives its measure; chart, table, export and summaries name a metric alike (#1408).
 */
final readonly class ExplorerMetricLabel
{
    public function __construct(
        private TranslatorInterface $translator,
        private ExplorerMetricProfileRegistry $profileRegistry,
        private ExplorerPluginDimensions $pluginDimensions,
    ) {
    }

    public function label(AnalysisMetricKey $metricKey, ?string $measureKey = null, ?string $locale = null): string
    {
        if (AnalysisMetricKey::MeasureDistribution === $metricKey && null !== $measureKey) {
            $measure = $this->pluginDimensions->measureLabel($measureKey);
            if ($measure instanceof TranslatableInterface) {
                return $this->measureLabel($measure, $locale);
            }
        }

        $profile = $this->profileRegistry->profileFor($metricKey);
        if ($profile instanceof ExplorerMetricProfileDefinition) {
            return $this->translator->trans($profile->labelTranslationKey, [], 'statistics', $locale);
        }

        return $this->translator->trans('stats.analysis_explorer.metric.'.$metricKey->value, [], 'statistics', $locale);
    }

    public function measureLabel(TranslatableInterface $measure, ?string $locale = null): string
    {
        return $this->translator->trans(
            'stats.analysis_explorer.metric_profile.measure_distribution_of',
            ['measure' => $measure->trans($this->translator, $locale)],
            'statistics',
            $locale,
        );
    }
}
