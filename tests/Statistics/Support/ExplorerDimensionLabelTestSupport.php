<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Support;

use App\Statistics\AnalysisExplorer\Application\ExplorerDimensionLabel;
use App\Statistics\AnalysisExplorer\Application\ExplorerMetricLabel;
use App\Statistics\AnalysisExplorer\Application\ExplorerMetricProfileRegistry;
use App\Statistics\AnalysisExplorer\Application\ExplorerPluginDimensions;
use App\Statistics\Application\Contract\HospitalAccessInterface;
use App\Statistics\Application\Contract\PluginAggregateAccessInterface;
use App\Statistics\Application\Contract\PluginDisplayNamesInterface;
use App\Statistics\Application\FactSource\EncounterFactSourceRegistry;
use App\Statistics\Application\OwnHospitalsScope;
use App\Statistics\GenericAnalysis\Registry\DimensionRegistry;
use App\Statistics\GenericAnalysis\Registry\MeasureRegistry;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Dimension and metric labels, plugin dimensions and measures for unit tests of the Analysis Explorer. A plugin's
 * display name is "Plugin <key>". Without fact sources every label is
 * the translation `stats.analysis_explorer.dimension.<key>` of the given translator.
 */
trait ExplorerDimensionLabelTestSupport
{
    protected function explorerDimensionLabels(TranslatorInterface $translator, ?ExplorerPluginDimensions $pluginDimensions = null): ExplorerDimensionLabel
    {
        return new ExplorerDimensionLabel($translator, $pluginDimensions ?? $this->explorerPluginDimensions());
    }

    protected function explorerMetricLabels(TranslatorInterface $translator, ?ExplorerPluginDimensions $pluginDimensions = null): ExplorerMetricLabel
    {
        return new ExplorerMetricLabel($translator, new ExplorerMetricProfileRegistry(), $pluginDimensions ?? $this->explorerPluginDimensions());
    }

    protected function explorerPluginDimensions(
        ?EncounterFactSourceRegistry $factSources = null,
        ?PluginAggregateAccessInterface $aggregateAccess = null,
        ?HospitalAccessInterface $hospitalAccess = null,
    ): ExplorerPluginDimensions {
        $factSources ??= new EncounterFactSourceRegistry([]);

        return new ExplorerPluginDimensions(
            new DimensionRegistry($factSources),
            new class implements PluginDisplayNamesInterface {
                #[\Override]
                public function displayName(string $pluginKey): TranslatableMessage
                {
                    return new TranslatableMessage('Plugin '.$pluginKey);
                }
            },
            new OwnHospitalsScope($hospitalAccess ?? $this->createStub(HospitalAccessInterface::class)),
            $aggregateAccess ?? $this->createStub(PluginAggregateAccessInterface::class),
            new MeasureRegistry($factSources),
        );
    }
}
