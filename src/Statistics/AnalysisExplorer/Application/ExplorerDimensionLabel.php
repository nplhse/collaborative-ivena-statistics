<?php

declare(strict_types=1);

namespace App\Statistics\AnalysisExplorer\Application;

use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The label of a dimension in the Analysis Explorer: the label a plugin gives its dimension (ADR 059), otherwise the
 * core translation.
 */
final readonly class ExplorerDimensionLabel
{
    public function __construct(
        private TranslatorInterface $translator,
        private ExplorerPluginDimensions $pluginDimensions,
    ) {
    }

    public function label(string $dimensionKey, ?string $locale = null): string
    {
        $pluginLabel = $this->pluginDimensions->label($dimensionKey);
        if ($pluginLabel instanceof TranslatableInterface) {
            return $pluginLabel->trans($this->translator, $locale);
        }

        return $this->translator->trans('stats.analysis_explorer.dimension.'.$dimensionKey, [], 'statistics', $locale);
    }

    /**
     * The label inside a sentence, `stats.analysis_explorer.dimension_inline.<key>`; a plugin dimension has one label.
     */
    public function inlineLabel(string $dimensionKey, ?string $locale = null): string
    {
        $pluginLabel = $this->pluginDimensions->label($dimensionKey);
        if ($pluginLabel instanceof TranslatableInterface) {
            return $pluginLabel->trans($this->translator, $locale);
        }

        return $this->translator->trans('stats.analysis_explorer.dimension_inline.'.$dimensionKey, [], 'statistics', $locale);
    }
}
