<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\AnalysisExplorer\Application;

use App\Statistics\AnalysisExplorer\Domain\DataSourceCapabilities;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDataSourceKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDimensionGrain;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDimensionKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisMetricKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\ChartPresentationType;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\DTO\StatisticsFilterPeriod;
use App\Statistics\Application\DTO\StatisticsFilterScope;
use App\Tests\Statistics\Support\AnalysisExplorerTestSupport;
use PHPUnit\Framework\TestCase;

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
                AnalysisDimensionGrain::Month,
                AnalysisDimensionGrain::Year,
                AnalysisDimensionGrain::Quarter,
                AnalysisDimensionGrain::Week,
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
                \App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisAxisRef::time(AnalysisDimensionGrain::Month),
                \App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisAxisRef::breakdown(AnalysisDimensionKey::Gender->value),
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
            rowAxis: \App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisAxisRef::breakdown(AnalysisDimensionKey::ClinicalResources->value),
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
            \App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisAxisRef::breakdown(AnalysisDimensionKey::ClinicalResources->value),
            \App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisAxisRef::breakdown(AnalysisDimensionKey::Gender->value),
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
}
