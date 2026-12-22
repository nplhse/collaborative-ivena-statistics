<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Support;

use App\Statistics\AnalysisExplorer\Application\ExplorerDimensionLabel;
use App\Statistics\AnalysisExplorer\Application\ExplorerPluginDimensions;
use App\Statistics\Application\Contract\HospitalAccessInterface;
use App\Statistics\Application\Contract\PluginAggregateAccessInterface;
use App\Statistics\Application\FactSource\EncounterFactSourceRegistry;
use App\Statistics\GenericAnalysis\Registry\DimensionRegistry;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Dimension labels and plugin dimensions for unit tests of the Analysis Explorer. Without fact sources every label is
 * the translation `stats.analysis_explorer.dimension.<key>` of the given translator.
 */
trait ExplorerDimensionLabelTestSupport
{
    protected function explorerDimensionLabels(TranslatorInterface $translator, ?ExplorerPluginDimensions $pluginDimensions = null): ExplorerDimensionLabel
    {
        return new ExplorerDimensionLabel($translator, $pluginDimensions ?? $this->explorerPluginDimensions());
    }

    protected function explorerPluginDimensions(
        ?EncounterFactSourceRegistry $factSources = null,
        ?PluginAggregateAccessInterface $aggregateAccess = null,
        ?HospitalAccessInterface $hospitalAccess = null,
    ): ExplorerPluginDimensions {
        $factSources ??= new EncounterFactSourceRegistry([]);

        return new ExplorerPluginDimensions(
            new DimensionRegistry($factSources),
            $factSources,
            $hospitalAccess ?? $this->createStub(HospitalAccessInterface::class),
            $aggregateAccess ?? $this->createStub(PluginAggregateAccessInterface::class),
        );
    }
}
