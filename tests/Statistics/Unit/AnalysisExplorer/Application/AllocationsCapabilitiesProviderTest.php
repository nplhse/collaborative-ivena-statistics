<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\AnalysisExplorer\Application;

use App\Statistics\AnalysisExplorer\Application\AllocationsCapabilitiesProvider;
use App\Statistics\AnalysisExplorer\Domain\DataSourceCapabilities;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisAxisRef;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDataSourceKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDimensionGrain;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDimensionKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisMetricKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\ChartPresentationType;
use App\Statistics\Application\Contract\HospitalAccessInterface;
use App\Statistics\Application\Contract\PluginAggregateAccessInterface;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\DTO\StatisticsFilterPeriod;
use App\Statistics\Application\DTO\StatisticsFilterScope;
use App\Statistics\Application\FactSource\EncounterFactSourceRegistry;
use App\Statistics\Contract\FactSource\EncounterFactSource;
use App\Statistics\Contract\FactSource\EncounterFactSourceProviderInterface;
use App\Statistics\Contract\FactSource\FactBucket;
use App\Statistics\Contract\FactSource\FactDimension;
use App\Statistics\Contract\FactSource\FactMeasure;
use App\Tests\Statistics\Support\AnalysisExplorerTestSupport;
use App\User\Domain\Entity\User;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\TranslatableMessage;

final class AllocationsCapabilitiesProviderTest extends TestCase
{
    use AnalysisExplorerTestSupport;

    public function testCapabilitiesIncludeExpectedDimensionsAndGrains(): void
    {
        $capabilities = $this->createAllocationsCapabilitiesProvider()->capabilities();

        self::assertCount(\count(AnalysisDimensionKey::allocationsCatalog()), $capabilities->dimensions);
        self::assertContains(AnalysisDimensionKey::Time->value, $capabilities->dimensions);
        self::assertContains(AnalysisDimensionKey::Gender->value, $capabilities->dimensions);
        self::assertContains(AnalysisDimensionKey::Urgency->value, $capabilities->dimensions);
        self::assertContains(AnalysisDimensionKey::AgeGroup->value, $capabilities->dimensions);
        self::assertSame(
            [
                AnalysisDimensionGrain::Day,
                AnalysisDimensionGrain::CalendarWeek,
                AnalysisDimensionGrain::CalendarMonth,
                AnalysisDimensionGrain::CalendarQuarter,
                AnalysisDimensionGrain::Year,
                AnalysisDimensionGrain::Week,
                AnalysisDimensionGrain::Month,
                AnalysisDimensionGrain::Quarter,
            ],
            $capabilities->timeGrainsFor(AnalysisDimensionKey::Time->value),
        );
        self::assertSame(
            [AnalysisDimensionGrain::Total],
            $capabilities->timeGrainsFor(AnalysisDimensionKey::Gender->value),
        );
    }

    public function testSupportsValidTimeConfiguration(): void
    {
        $capabilities = $this->createAllocationsCapabilitiesProvider()->capabilities();
        $config = $this->createConfig($capabilities, AnalysisDimensionKey::Time, AnalysisDimensionGrain::Month);

        self::assertTrue($capabilities->supports($config));
    }

    public function testChartTypesForGenderMonthIncludeGroupedBar(): void
    {
        $capabilities = $this->createAllocationsCapabilitiesProvider()->capabilities();
        $config = $this->createConfig($capabilities, AnalysisDimensionKey::Gender, AnalysisDimensionGrain::Month)
            ->withPresentation(new \App\Statistics\AnalysisExplorer\Domain\PresentationConfig(chartType: ChartPresentationType::GroupedBar));

        self::assertContains(ChartPresentationType::GroupedBar, $capabilities->chartTypesFor($config));
        self::assertTrue($capabilities->supports($config));
    }

    public function testChartTypesForGenderTotalExcludeGroupedBar(): void
    {
        $capabilities = $this->createAllocationsCapabilitiesProvider()->capabilities();
        $config = $this->createConfig($capabilities, AnalysisDimensionKey::Gender, AnalysisDimensionGrain::Total);

        self::assertSame(
            [ChartPresentationType::Bar, ChartPresentationType::Line],
            $capabilities->chartTypesFor($config),
        );
    }

    public function testChartTypesForExplicitColumnAxisIncludeStackedBarAndHeatmap(): void
    {
        $capabilities = $this->createAllocationsCapabilitiesProvider()->capabilities();
        $config = $this->createConfig($capabilities, AnalysisDimensionKey::Time, AnalysisDimensionGrain::Month)
            ->withAxes(
                AnalysisAxisRef::time(AnalysisDimensionGrain::Month),
                AnalysisAxisRef::breakdown(AnalysisDimensionKey::Gender->value),
            );

        self::assertSame(
            [
                ChartPresentationType::GroupedBar,
                ChartPresentationType::StackedBar,
                ChartPresentationType::Line,
                ChartPresentationType::Heatmap,
            ],
            $capabilities->chartTypesFor($config),
        );
    }

    private function createConfig(
        DataSourceCapabilities $capabilities,
        AnalysisDimensionKey $dimension,
        AnalysisDimensionGrain $grain,
    ): \App\Statistics\AnalysisExplorer\Domain\AnalysisViewConfig {
        [$rowAxis, $columnAxis] = new \App\Statistics\AnalysisExplorer\Application\AnalysisAxisUpgradeMapper()
            ->fromLegacyDimension($dimension, $grain);

        return new \App\Statistics\AnalysisExplorer\Domain\AnalysisViewConfig(
            dataSourceKey: $capabilities->dataSourceKey,
            metricKeys: [$capabilities->defaultMetric],
            visualMetricKey: $capabilities->defaultMetric,
            rowAxis: $rowAxis,
            columnAxis: $columnAxis,
            statisticsFilter: new StatisticsFilter(
                scope: StatisticsFilterScope::Public,
                hospitalId: null,
                cohortType: null,
                period: StatisticsFilterPeriod::Last12Months,
            ),
            presentation: new \App\Statistics\AnalysisExplorer\Domain\PresentationConfig(
                chartType: $capabilities->defaultChartType,
            ),
            title: 'Test',
        );
    }

    public function testChartTypesForClinicalResourcesUseBarAndGroupedBarWithColumnAxis(): void
    {
        $capabilities = $this->createAllocationsCapabilitiesProvider()->capabilities();
        $singleSeriesConfig = new \App\Statistics\AnalysisExplorer\Domain\AnalysisViewConfig(
            dataSourceKey: AnalysisDataSourceKey::Allocations,
            metricKeys: [AnalysisMetricKey::PrevalenceRate],
            visualMetricKey: AnalysisMetricKey::PrevalenceRate,
            rowAxis: AnalysisAxisRef::breakdown(AnalysisDimensionKey::ClinicalResources->value),
            columnAxis: null,
            statisticsFilter: new StatisticsFilter(
                scope: StatisticsFilterScope::Public,
                hospitalId: null,
                cohortType: null,
                period: StatisticsFilterPeriod::Last12Months,
            ),
            presentation: new \App\Statistics\AnalysisExplorer\Domain\PresentationConfig(
                chartType: ChartPresentationType::Bar,
            ),
            title: 'Clinical resources overview',
        );
        $groupedConfig = $singleSeriesConfig->withAxes(
            AnalysisAxisRef::breakdown(AnalysisDimensionKey::ClinicalResources->value),
            AnalysisAxisRef::breakdown(AnalysisDimensionKey::Gender->value),
        )->withPresentation(new \App\Statistics\AnalysisExplorer\Domain\PresentationConfig(
            chartType: ChartPresentationType::GroupedBar,
        ));

        self::assertSame(
            [ChartPresentationType::Bar, ChartPresentationType::Line],
            $capabilities->chartTypesFor($singleSeriesConfig),
        );
        self::assertSame(
            [
                ChartPresentationType::GroupedBar,
                ChartPresentationType::StackedBar,
                ChartPresentationType::Line,
                ChartPresentationType::Heatmap,
            ],
            $capabilities->chartTypesFor($groupedConfig),
        );
        self::assertContains(AnalysisDimensionKey::ClinicalResources->value, $capabilities->dimensions);
        self::assertContains(AnalysisDimensionKey::ClinicalFeatures->value, $capabilities->dimensions);
    }

    public function testScopedCapabilitiesExcludeHospitalOnPublicScope(): void
    {
        $provider = $this->createAllocationsCapabilitiesProvider();
        $unscoped = $provider->capabilities();
        $scoped = $provider->capabilitiesFor(null, new StatisticsFilter(
            scope: StatisticsFilterScope::Public,
            hospitalId: null,
            cohortType: null,
            period: StatisticsFilterPeriod::Last12Months,
        ));

        self::assertContains(AnalysisDimensionKey::Hospital->value, $unscoped->dimensions);
        self::assertNotContains(AnalysisDimensionKey::Hospital->value, $scoped->dimensions);
        self::assertNotContains(AnalysisDimensionKey::State->value, $scoped->dimensions);
        self::assertNotContains(AnalysisDimensionKey::DispatchArea->value, $scoped->dimensions);
        self::assertContains(AnalysisDimensionKey::Gender->value, $scoped->dimensions);
    }

    public function testOwnHospitalsWithTheGrantGetThePluginDimensionsInTheirGroup(): void
    {
        $capabilities = $this->pluginProvider(granted: true)->capabilitiesFor(new User(), $this->myHospitals());

        self::assertContains('stay.linkage', $capabilities->dimensions);
        self::assertContains('stay.class', $capabilities->dimensions);
        self::assertEquals(new TranslatableMessage('Plugin stay'), $capabilities->pluginGroups['stay.linkage']);
        self::assertTrue($capabilities->supportsAxis(new AnalysisAxisRef('stay.linkage', AnalysisDimensionGrain::Total)));
    }

    public function testWithoutTheGrantThePluginDimensionsAreNotOffered(): void
    {
        $capabilities = $this->pluginProvider(granted: false)->capabilitiesFor(new User(), $this->myHospitals());

        self::assertNotContains('stay.linkage', $capabilities->dimensions);
        self::assertSame([], $capabilities->pluginGroups);
        self::assertFalse($capabilities->supportsAxis(new AnalysisAxisRef('stay.linkage', AnalysisDimensionGrain::Total)));
    }

    public function testTheAssistantGetsCoreDimensionsOnly(): void
    {
        $capabilities = $this->pluginProvider(granted: true)->capabilitiesFor(new User(), $this->myHospitals())->withoutPluginDimensions();

        self::assertNotContains('stay.linkage', $capabilities->dimensions);
        self::assertContains(AnalysisDimensionKey::Gender->value, $capabilities->dimensions);
    }

    public function testAMeasureOfAGrantedPluginBringsTheMeasureMetric(): void
    {
        $capabilities = $this->pluginProvider(granted: true)->capabilitiesFor(new User(), $this->myHospitals());

        self::assertContains(AnalysisMetricKey::MeasureDistribution, $capabilities->primaryMetrics);
        self::assertEquals(['stay.minutes' => new TranslatableMessage('Plugin stay')], $capabilities->measureGroups);
        self::assertSame(AnalysisMetricKey::MeasureDistribution, $capabilities->metricForChoice('stay.minutes'));
        self::assertSame(AnalysisMetricKey::AllocationCount, $capabilities->metricForChoice('allocation_count'));
        self::assertNull($capabilities->metricForChoice('measure_distribution'));
        self::assertNull($capabilities->metricForChoice('stay.unknown'));
    }

    public function testWithoutTheGrantThereIsNoMeasureMetric(): void
    {
        $capabilities = $this->pluginProvider(granted: false)->capabilitiesFor(new User(), $this->myHospitals());

        self::assertNotContains(AnalysisMetricKey::MeasureDistribution, $capabilities->primaryMetrics);
        self::assertSame([], $capabilities->measureGroups);
        self::assertNull($capabilities->metricForChoice('stay.minutes'));
    }

    public function testTheAssistantGetsNoMeasure(): void
    {
        $capabilities = $this->pluginProvider(granted: true)->capabilitiesFor(new User(), $this->myHospitals())->withoutPluginDimensions();

        self::assertNotContains(AnalysisMetricKey::MeasureDistribution, $capabilities->primaryMetrics);
        self::assertSame([], $capabilities->measureGroups);
    }

    public function testTheRunnerKnowsEveryPluginDimension(): void
    {
        self::assertContains('stay.linkage', $this->pluginProvider(granted: false)->capabilities()->dimensions);
    }

    private function pluginProvider(bool $granted): AllocationsCapabilitiesProvider
    {
        $provider = new class implements EncounterFactSourceProviderInterface {
            #[\Override]
            public static function factSources(): array
            {
                return [new EncounterFactSource(
                    pluginKey: 'stay',
                    key: 'stay.stay',
                    table: 'stay_facts',
                    label: new TranslatableMessage('Stay record'),
                    dimensions: [new FactDimension('stay.class', 'class', new TranslatableMessage('Length of stay'), [
                        new FactBucket('short', new TranslatableMessage('short')),
                    ])],
                    measures: [new FactMeasure('stay.minutes', 'minutes', new TranslatableMessage('Minutes in hospital'))],
                    pluginRecord: true,
                )];
            }
        };
        $access = $this->createStub(PluginAggregateAccessInterface::class);
        $access->method('canViewAggregates')->willReturn($granted);
        $hospitalAccess = $this->createStub(HospitalAccessInterface::class);
        $hospitalAccess->method('canUseMyHospitalsScope')->willReturn(true);
        $hospitalAccess->method('accessibleHospitalIds')->willReturn([3]);

        return new AllocationsCapabilitiesProvider(
            $this->createDimensionPolicy(),
            $this->createExplorerMetricCatalog(),
            $this->createExplorerMetricCapabilityPolicy(),
            $this->explorerPluginDimensions(new EncounterFactSourceRegistry([$provider]), $access, $hospitalAccess),
        );
    }

    private function myHospitals(): StatisticsFilter
    {
        return new StatisticsFilter(StatisticsFilterScope::MyHospitals, null, null, StatisticsFilterPeriod::Last12Months);
    }
}
