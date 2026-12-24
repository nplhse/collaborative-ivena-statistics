<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\AnalysisExplorer\Application;

use App\Statistics\AnalysisExplorer\Application\AnalysisAxisResolver;
use App\Statistics\AnalysisExplorer\Application\AnalysisViewConfigNormalizer;
use App\Statistics\AnalysisExplorer\Application\ExplorerAnalysisFilterPolicy;
use App\Statistics\AnalysisExplorer\Application\ExplorerConfigPreviewFactory;
use App\Statistics\AnalysisExplorer\Application\ExplorerTitleFactory;
use App\Statistics\AnalysisExplorer\Domain\AnalysisViewConfig;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisAxisRef;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDataSourceKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDimensionGrain;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDimensionKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisMetricKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\ChartPresentationType;
use App\Statistics\AnalysisExplorer\Domain\Enum\TableLayout;
use App\Statistics\AnalysisExplorer\Domain\PresentationConfig;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\DTO\StatisticsFilterPeriod;
use App\Statistics\Application\DTO\StatisticsFilterScope;
use App\Tests\Statistics\Support\AnalysisExplorerTestSupport;
use App\Tests\Statistics\Support\ExplorerDimensionLabelTestSupport;
use PHPUnit\Framework\TestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

final class AnalysisViewConfigNormalizerTest extends TestCase
{
    use ExplorerDimensionLabelTestSupport;

    use AnalysisExplorerTestSupport;

    public function testNormalizesTimeRowsWithGenderColumnsBarToGroupedBar(): void
    {
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturn('Title');

        $normalizer = new AnalysisViewConfigNormalizer(
            $this->createDataSourceCapabilitiesRegistry(),
            new ExplorerTitleFactory($this->explorerDimensionLabels($translator), $this->explorerMetricLabels($translator), $translator),
            new AnalysisAxisResolver(),
            new ExplorerConfigPreviewFactory(),
            $this->createExplorerMetricCapabilityPolicy(),
            new ExplorerAnalysisFilterPolicy(),
            $this->createSecurityWithoutUser(),
        );

        $config = new AnalysisViewConfig(
            dataSourceKey: AnalysisDataSourceKey::Allocations,
            metricKeys: [AnalysisMetricKey::AllocationCount],
            visualMetricKey: AnalysisMetricKey::AllocationCount,
            rowAxis: AnalysisAxisRef::time(AnalysisDimensionGrain::Month),
            columnAxis: AnalysisAxisRef::breakdown(AnalysisDimensionKey::Gender->value),
            statisticsFilter: new StatisticsFilter(
                scope: StatisticsFilterScope::Public,
                hospitalId: null,
                cohortType: null,
                period: StatisticsFilterPeriod::Last12Months,
            ),
            presentation: new PresentationConfig(chartType: ChartPresentationType::Bar),
            title: 'Old title',
        );

        $normalized = $normalizer->normalize($config);

        self::assertSame(AnalysisDimensionKey::Time->value, $normalized->rowAxis->dimensionKey);
        self::assertSame(AnalysisDimensionKey::Gender->value, $normalized->columnAxis?->dimensionKey);
        self::assertSame(ChartPresentationType::GroupedBar, $normalized->presentation->chartType);
    }

    public function testNormalizesCategoryRowGrainToTotal(): void
    {
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturn('Title');

        $normalizer = new AnalysisViewConfigNormalizer(
            $this->createDataSourceCapabilitiesRegistry(),
            new ExplorerTitleFactory($this->explorerDimensionLabels($translator), $this->explorerMetricLabels($translator), $translator),
            new AnalysisAxisResolver(),
            new ExplorerConfigPreviewFactory(),
            $this->createExplorerMetricCapabilityPolicy(),
            new ExplorerAnalysisFilterPolicy(),
            $this->createSecurityWithoutUser(),
        );

        $config = new AnalysisViewConfig(
            dataSourceKey: AnalysisDataSourceKey::Allocations,
            metricKeys: [AnalysisMetricKey::AllocationCount],
            visualMetricKey: AnalysisMetricKey::AllocationCount,
            rowAxis: new AnalysisAxisRef(AnalysisDimensionKey::Gender->value, AnalysisDimensionGrain::Month),
            columnAxis: null,
            statisticsFilter: new StatisticsFilter(
                scope: StatisticsFilterScope::Public,
                hospitalId: null,
                cohortType: null,
                period: StatisticsFilterPeriod::Last12Months,
            ),
            presentation: new PresentationConfig(chartType: ChartPresentationType::Bar),
            title: 'Old title',
        );

        $normalized = $normalizer->normalize($config);

        self::assertSame(AnalysisDimensionGrain::Total, $normalized->rowAxis->resolvedGrain());
    }

    public function testForcesBoxPlotForDistributionProfile(): void
    {
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturn('Title');

        $normalizer = new AnalysisViewConfigNormalizer(
            $this->createDataSourceCapabilitiesRegistry(),
            new ExplorerTitleFactory($this->explorerDimensionLabels($translator), $this->explorerMetricLabels($translator), $translator),
            new AnalysisAxisResolver(),
            new ExplorerConfigPreviewFactory(),
            $this->createExplorerMetricCapabilityPolicy(),
            new ExplorerAnalysisFilterPolicy(),
            $this->createSecurityWithoutUser(),
        );

        $config = new AnalysisViewConfig(
            dataSourceKey: AnalysisDataSourceKey::Hospitals,
            metricKeys: [AnalysisMetricKey::BedsDistribution, AnalysisMetricKey::AvgBeds],
            visualMetricKey: AnalysisMetricKey::BedsDistribution,
            rowAxis: AnalysisAxisRef::breakdown(AnalysisDimensionKey::HospitalTier->value),
            columnAxis: AnalysisAxisRef::breakdown(AnalysisDimensionKey::HospitalLocation->value),
            statisticsFilter: new StatisticsFilter(
                scope: StatisticsFilterScope::Public,
                hospitalId: null,
                cohortType: null,
                period: StatisticsFilterPeriod::Last12Months,
            ),
            presentation: new PresentationConfig(chartType: ChartPresentationType::Bar),
            title: 'Beds distribution',
        );

        $normalized = $normalizer->normalize($config);

        self::assertSame(ChartPresentationType::BoxPlot, $normalized->presentation->chartType);
        self::assertSame([AnalysisMetricKey::BedsDistribution], $normalized->metricKeys);
        self::assertSame(AnalysisDimensionKey::HospitalLocation->value, $normalized->columnAxis?->dimensionKey);
        self::assertSame(TableLayout::Flat, $normalized->presentation->tableLayout);
    }

    public function testAMeasureTheViewerMayNotUseFallsBackToTheDefaultMetric(): void
    {
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturn('Title');

        $normalizer = new AnalysisViewConfigNormalizer(
            $this->createDataSourceCapabilitiesRegistry(),
            new ExplorerTitleFactory($this->explorerDimensionLabels($translator), $this->explorerMetricLabels($translator), $translator),
            new AnalysisAxisResolver(),
            new ExplorerConfigPreviewFactory(),
            $this->createExplorerMetricCapabilityPolicy(),
            new ExplorerAnalysisFilterPolicy(),
            $this->createSecurityWithoutUser(),
        );

        $config = new AnalysisViewConfig(
            dataSourceKey: AnalysisDataSourceKey::Allocations,
            metricKeys: [AnalysisMetricKey::MeasureDistribution],
            visualMetricKey: AnalysisMetricKey::MeasureDistribution,
            rowAxis: AnalysisAxisRef::breakdown(AnalysisDimensionKey::Gender->value),
            columnAxis: null,
            statisticsFilter: new StatisticsFilter(
                scope: StatisticsFilterScope::Public,
                hospitalId: null,
                cohortType: null,
                period: StatisticsFilterPeriod::Last12Months,
            ),
            presentation: new PresentationConfig(chartType: ChartPresentationType::BoxPlot),
            title: 'Length of stay',
            measureKey: 'stay.minutes',
        );

        $normalized = $normalizer->normalize($config);

        self::assertSame(AnalysisMetricKey::AllocationCount, $normalized->visualMetricKey);
        self::assertNull($normalized->measureKey);
        self::assertNotSame(ChartPresentationType::BoxPlot, $normalized->presentation->chartType);
    }

    public function testKeepsFlatLayoutWhenAColumnAxisIsPresent(): void
    {
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturn('Title');

        $normalizer = new AnalysisViewConfigNormalizer(
            $this->createDataSourceCapabilitiesRegistry(),
            new ExplorerTitleFactory($this->explorerDimensionLabels($translator), $this->explorerMetricLabels($translator), $translator),
            new AnalysisAxisResolver(),
            new ExplorerConfigPreviewFactory(),
            $this->createExplorerMetricCapabilityPolicy(),
            new ExplorerAnalysisFilterPolicy(),
            $this->createSecurityWithoutUser(),
        );

        $config = new AnalysisViewConfig(
            dataSourceKey: AnalysisDataSourceKey::Allocations,
            metricKeys: [AnalysisMetricKey::AllocationCount],
            visualMetricKey: AnalysisMetricKey::AllocationCount,
            rowAxis: AnalysisAxisRef::breakdown(AnalysisDimensionKey::AgeGroup->value),
            columnAxis: AnalysisAxisRef::breakdown(AnalysisDimensionKey::Urgency->value),
            statisticsFilter: new StatisticsFilter(
                scope: StatisticsFilterScope::Public,
                hospitalId: null,
                cohortType: null,
                period: StatisticsFilterPeriod::Last12Months,
            ),
            presentation: new PresentationConfig(
                chartType: ChartPresentationType::Bar,
                tableLayout: TableLayout::Flat,
            ),
            title: 'Age group distribution',
        );

        $normalized = $normalizer->normalize($config);

        self::assertSame(TableLayout::Flat, $normalized->presentation->tableLayout);
        self::assertSame(AnalysisDimensionKey::Urgency->value, $normalized->columnAxis?->dimensionKey);
    }

    public function testMetricsAsRowsFallsBackToMatrixForASingleMetric(): void
    {
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturn('Title');

        $normalizer = new AnalysisViewConfigNormalizer(
            $this->createDataSourceCapabilitiesRegistry(),
            new ExplorerTitleFactory($this->explorerDimensionLabels($translator), $this->explorerMetricLabels($translator), $translator),
            new AnalysisAxisResolver(),
            new ExplorerConfigPreviewFactory(),
            $this->createExplorerMetricCapabilityPolicy(),
            new ExplorerAnalysisFilterPolicy(),
            $this->createSecurityWithoutUser(),
        );

        $config = new AnalysisViewConfig(
            dataSourceKey: AnalysisDataSourceKey::Allocations,
            metricKeys: [AnalysisMetricKey::AllocationCount],
            visualMetricKey: AnalysisMetricKey::AllocationCount,
            rowAxis: AnalysisAxisRef::breakdown(AnalysisDimensionKey::AgeGroup->value),
            columnAxis: AnalysisAxisRef::breakdown(AnalysisDimensionKey::Urgency->value),
            statisticsFilter: new StatisticsFilter(
                scope: StatisticsFilterScope::Public,
                hospitalId: null,
                cohortType: null,
                period: StatisticsFilterPeriod::Last12Months,
            ),
            presentation: new PresentationConfig(
                chartType: ChartPresentationType::Bar,
                tableLayout: TableLayout::MatrixMetricsAsRows,
            ),
            title: 'Age group distribution',
        );

        $normalized = $normalizer->normalize($config);

        self::assertSame(TableLayout::Matrix, $normalized->presentation->tableLayout);
    }
}
