<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\AnalysisExplorer\Application;

use App\Statistics\AnalysisExplorer\Application\ExplorerMetricLabel;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisMetricKey;
use App\Statistics\Application\FactSource\EncounterFactSourceRegistry;
use App\Statistics\Contract\FactSource\EncounterFactSource;
use App\Statistics\Contract\FactSource\EncounterFactSourceProviderInterface;
use App\Statistics\Contract\FactSource\FactMeasure;
use App\Tests\Statistics\Support\ExplorerDimensionLabelTestSupport;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatorInterface;

final class ExplorerMetricLabelTest extends TestCase
{
    use ExplorerDimensionLabelTestSupport;

    public function testTheBoxPlotOfAMeasureIsNamedAfterThePluginsLabel(): void
    {
        self::assertSame(
            'stats.analysis_explorer.metric_profile.measure_distribution_of(Minutes in hospital)',
            $this->labels()->label(AnalysisMetricKey::MeasureDistribution, 'stay.minutes'),
        );
    }

    public function testAnUnknownMeasureFallsBackToTheGeneralBoxPlotLabel(): void
    {
        self::assertSame(
            'stats.analysis_explorer.metric_profile.measure_distribution',
            $this->labels()->label(AnalysisMetricKey::MeasureDistribution, 'gone.minutes'),
        );
    }

    public function testAMetricWithoutProfileUsesItsOwnTranslation(): void
    {
        self::assertSame(
            'stats.analysis_explorer.metric.allocation_count',
            $this->labels()->label(AnalysisMetricKey::AllocationCount),
        );
    }

    private function labels(): ExplorerMetricLabel
    {
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(
            static fn (string $id, array $parameters = []): string => [] === $parameters ? $id : $id.'('.implode(',', $parameters).')',
        );

        $provider = new class implements EncounterFactSourceProviderInterface {
            #[\Override]
            public static function factSources(): array
            {
                return [new EncounterFactSource(
                    pluginKey: 'stay',
                    key: 'stay.stay',
                    table: 'stay_facts',
                    label: new TranslatableMessage('Stay record'),
                    dimensions: [],
                    measures: [new FactMeasure('stay.minutes', 'minutes', new TranslatableMessage('Minutes in hospital'))],
                    pluginRecord: true,
                )];
            }
        };

        return $this->explorerMetricLabels($translator, $this->explorerPluginDimensions(new EncounterFactSourceRegistry([$provider])));
    }
}
