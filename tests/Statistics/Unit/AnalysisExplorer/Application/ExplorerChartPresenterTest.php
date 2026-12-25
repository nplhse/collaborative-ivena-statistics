<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\AnalysisExplorer\Application;

use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisAxisRef;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisResultRow;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisRunResult;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisTotals;
use App\Statistics\AnalysisExplorer\Domain\DTO\BoxPlotStats;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDimensionGrain;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDimensionKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisMetricKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\ChartPresentationType;
use App\Statistics\AnalysisExplorer\Domain\Enum\ExplorerChartRowLimit;
use App\Statistics\AnalysisExplorer\Domain\PresentationConfig;
use App\Statistics\Application\TimeSeries\TimeSeriesDataLevel;
use App\Tests\Statistics\Support\AnalysisExplorerTestSupport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ExplorerChartPresenterTest extends TestCase
{
    use AnalysisExplorerTestSupport;

    public function testIncompletePeriodsAreMarkedAndMissingOnesAreGaps(): void
    {
        $result = new AnalysisRunResult(
            title: 'T',
            metricKeys: [AnalysisMetricKey::AllocationCount],
            visualMetricKey: AnalysisMetricKey::AllocationCount,
            rowAxis: AnalysisAxisRef::time(AnalysisDimensionGrain::CalendarMonth),
            columnAxis: null,
            rows: [
                new AnalysisResultRow('202401', 'Jan 2024', null, null, ['allocation_count' => 4]),
                new AnalysisResultRow('202402', 'Feb 2024', null, null, ['allocation_count' => null]),
                new AnalysisResultRow('202403', 'Mar 2024', null, null, ['allocation_count' => 2]),
            ],
            totals: new AnalysisTotals([]),
            dataLevels: ['202401' => TimeSeriesDataLevel::Complete, '202402' => TimeSeriesDataLevel::Missing, '202403' => TimeSeriesDataLevel::Partial],
        );

        $spec = $this->createExplorerChartPresenter()->buildSpecs($result, new PresentationConfig(chartType: ChartPresentationType::Line))['line'];

        self::assertSame([4.0, null, 2.0], $spec['values']);
        self::assertSame([false, false, true], $spec['incomplete']);
        self::assertNotNull($spec['absentLabels'][1]);
    }

    public function testASeasonalAxisNamesItsYears(): void
    {
        $result = new AnalysisRunResult(
            title: 'T',
            metricKeys: [AnalysisMetricKey::AllocationCount],
            visualMetricKey: AnalysisMetricKey::AllocationCount,
            rowAxis: AnalysisAxisRef::time(AnalysisDimensionGrain::Month),
            columnAxis: null,
            rows: [new AnalysisResultRow('1', 'Jan', null, null, ['allocation_count' => 4])],
            totals: new AnalysisTotals([]),
            seasonalYears: '2022–2024',
        );

        $spec = $this->createExplorerChartPresenter()->buildSpecs($result, new PresentationConfig(chartType: ChartPresentationType::Bar))['bar'];

        self::assertSame('Month, 2022–2024', $spec['xAxisLabel']);
    }

    public function testAHeatmapNamesAnIncompletePeriodInItsLabel(): void
    {
        $result = new AnalysisRunResult(
            title: 'T',
            metricKeys: [AnalysisMetricKey::AllocationCount],
            visualMetricKey: AnalysisMetricKey::AllocationCount,
            rowAxis: AnalysisAxisRef::time(AnalysisDimensionGrain::CalendarMonth),
            columnAxis: AnalysisAxisRef::breakdown(AnalysisDimensionKey::Gender->value),
            rows: [
                new AnalysisResultRow('202401', 'Jan 2024', '1', 'Male', ['allocation_count' => 4]),
                new AnalysisResultRow('202402', 'Feb 2024', '1', 'Male', ['allocation_count' => 2]),
            ],
            totals: new AnalysisTotals([]),
            dataLevels: ['202401' => TimeSeriesDataLevel::Complete, '202402' => TimeSeriesDataLevel::Partial],
        );

        $spec = $this->createExplorerChartPresenter()->buildSpecs($result, new PresentationConfig(chartType: ChartPresentationType::Heatmap))['heatmap'];

        self::assertSame(['Jan 2024', 'Feb 2024 (stats.time_series.incomplete)'], $spec['rowLabels']);
    }

    /**
     * #2996: B is hidden everywhere; A is hidden, zero or shown.
     *
     * @param array<string, string> $hiddenBuckets
     */
    #[DataProvider('provideHiddenCharts')]
    public function testAChartWithoutAShownValueAboveZeroIsMarkedAsHidden(ChartPresentationType $type, bool $columns, array $hiddenBuckets, ?int $shown, bool $expected): void
    {
        $metric = ChartPresentationType::BoxPlot === $type ? AnalysisMetricKey::BedsDistribution : AnalysisMetricKey::AllocationCount;
        $seriesKey = $columns ? 'x' : null;
        $rows = [];
        foreach (['A', 'B'] as $bucket) {
            $value = isset($hiddenBuckets[$bucket]) ? null : $shown;
            $rows[] = ChartPresentationType::BoxPlot === $type
                ? new AnalysisResultRow($bucket, $bucket, $seriesKey, $seriesKey, [], null === $value ? null : new BoxPlotStats(12, 50.0, 100.0, 200.0, 300.0, 400.0))
                : new AnalysisResultRow($bucket, $bucket, $seriesKey, $seriesKey, ['allocation_count' => $value]);
        }
        $labels = [];
        foreach ($hiddenBuckets as $bucket => $text) {
            $labels[AnalysisRunResult::cellKey($bucket, $seriesKey)] = [AnalysisRunResult::ALL_METRICS => $text];
        }

        $specs = $this->createExplorerChartPresenter()->buildSpecs(new AnalysisRunResult(
            title: 'T',
            metricKeys: [$metric],
            visualMetricKey: $metric,
            rowAxis: AnalysisAxisRef::breakdown(AnalysisDimensionKey::Department->value),
            columnAxis: $columns ? AnalysisAxisRef::breakdown(AnalysisDimensionKey::Gender->value) : null,
            rows: $rows,
            totals: new AnalysisTotals([]),
            suppressedLabels: $labels,
        ), new PresentationConfig(chartType: $type));

        self::assertSame($expected, $specs[$type->value]['allHidden'] ?? false);
    }

    /**
     * @return iterable<string, array{ChartPresentationType, bool, array<string, string>, ?int, bool}>
     */
    public static function provideHiddenCharts(): iterable
    {
        $both = ['A' => '< 10', 'B' => '< 10'];
        foreach ([[ChartPresentationType::Bar, false], [ChartPresentationType::GroupedBar, true], [ChartPresentationType::Heatmap, true]] as [$type, $columns]) {
            yield $type->value.', all hidden' => [$type, $columns, $both, null, true];
            yield $type->value.', a zero next to a hidden value' => [$type, $columns, ['B' => '< 10'], 0, true];
            yield $type->value.', one shown' => [$type, $columns, ['B' => '< 10'], 12, false];
            yield $type->value.', only zeros' => [$type, $columns, [], 0, false];
        }
        foreach (['one series' => false, 'several series' => true] as $name => $columns) {
            yield 'box plot, '.$name.', all hidden' => [ChartPresentationType::BoxPlot, $columns, $both, null, true];
            yield 'box plot, '.$name.', one box' => [ChartPresentationType::BoxPlot, $columns, ['B' => '< 10'], 12, false];
            yield 'box plot, '.$name.', no recorded values' => [ChartPresentationType::BoxPlot, $columns, [], null, false];
        }
    }

    public function testLimitsCategoricalRowsWhenTopFiveConfigured(): void
    {
        $presenter = $this->createExplorerChartPresenter();
        $rows = [];
        foreach ([50, 40, 30, 20, 10, 5, 1] as $index => $value) {
            $rows[] = new AnalysisResultRow(
                bucket: (string) $index,
                bucketLabel: 'Spec '.$index,
                seriesKey: null,
                seriesLabel: null,
                metricValues: ['allocation_count' => $value],
            );
        }

        $result = new AnalysisRunResult(
            title: 'Speciality distribution',
            metricKeys: [AnalysisMetricKey::AllocationCount],
            visualMetricKey: AnalysisMetricKey::AllocationCount,
            rowAxis: AnalysisAxisRef::breakdown(AnalysisDimensionKey::Department->value),
            columnAxis: null,
            rows: $rows,
            totals: new AnalysisTotals(grand: ['allocation_count' => 156]),
        );

        $limitedPresentation = new PresentationConfig(
            chartType: ChartPresentationType::Bar,
            chartRowLimit: ExplorerChartRowLimit::Top5,
        );
        $specs = $presenter->buildSpecs($result, $limitedPresentation);

        self::assertCount(5, $specs['bar']['labels']);
        self::assertSame('Spec 0', $specs['bar']['labels'][0]);
        self::assertNotContains('Other', $specs['bar']['labels']);

        $allPresentation = new PresentationConfig(
            chartType: ChartPresentationType::Bar,
            chartRowLimit: ExplorerChartRowLimit::All,
        );
        $fullSpecs = $presenter->buildSpecs($result, $allPresentation);

        self::assertCount(7, $fullSpecs['bar']['labels']);
    }

    public function testHiddenCellsAreGapsWithTheirText(): void
    {
        // #1859: one series (B hidden) and two series (Female of B hidden).
        $presenter = $this->createExplorerChartPresenter();
        $single = new AnalysisRunResult(
            title: 'Departments',
            metricKeys: [AnalysisMetricKey::AllocationCount],
            visualMetricKey: AnalysisMetricKey::AllocationCount,
            rowAxis: AnalysisAxisRef::breakdown(AnalysisDimensionKey::Department->value),
            columnAxis: null,
            rows: [
                new AnalysisResultRow('1', 'A', null, null, ['allocation_count' => 30]),
                new AnalysisResultRow('2', 'B', null, null, ['allocation_count' => null]),
            ],
            totals: new AnalysisTotals(grand: ['allocation_count' => 35]),
            suppressedLabels: [AnalysisRunResult::cellKey('2', null) => [AnalysisRunResult::ALL_METRICS => '< 10']],
        );

        $bar = $presenter->buildSpecs($single, new PresentationConfig(chartType: ChartPresentationType::Bar))['bar'];
        self::assertSame([30.0, null], $bar['values']);
        self::assertSame([null, '< 10'], $bar['suppressedLabels']);

        $matrix = new AnalysisRunResult(
            title: 'Departments by gender',
            metricKeys: [AnalysisMetricKey::AllocationCount],
            visualMetricKey: AnalysisMetricKey::AllocationCount,
            rowAxis: AnalysisAxisRef::breakdown(AnalysisDimensionKey::Department->value),
            columnAxis: AnalysisAxisRef::breakdown(AnalysisDimensionKey::Gender->value),
            rows: [
                new AnalysisResultRow('1', 'A', 'm', 'Male', ['allocation_count' => 20]),
                new AnalysisResultRow('1', 'A', 'f', 'Female', ['allocation_count' => 25]),
                new AnalysisResultRow('2', 'B', 'm', 'Male', ['allocation_count' => 12]),
                new AnalysisResultRow('2', 'B', 'f', 'Female', ['allocation_count' => null]),
            ],
            totals: new AnalysisTotals(grand: ['allocation_count' => 60]),
            suppressedLabels: [AnalysisRunResult::cellKey('2', 'f') => [AnalysisRunResult::ALL_METRICS => '< 10']],
        );

        $grouped = $presenter->buildSpecs($matrix, new PresentationConfig(chartType: ChartPresentationType::GroupedBar))['grouped_bar'];
        self::assertSame([20.0, 12.0], $grouped['series'][0]['data']);
        self::assertSame([null, null], $grouped['series'][0]['suppressedLabels']);
        self::assertSame([25.0, null], $grouped['series'][1]['data']);
        self::assertSame([null, '< 10'], $grouped['series'][1]['suppressedLabels']);

        $heatmap = $presenter->buildSpecs($matrix, new PresentationConfig(chartType: ChartPresentationType::Heatmap))['heatmap'];
        self::assertSame([[20.0, 25.0], [12.0, null]], $heatmap['matrix']);
        self::assertSame([[null, null], [null, '< 10']], $heatmap['suppressedLabels']);
    }

    public function testDoesNotLimitTemporalRowAxis(): void
    {
        $presenter = $this->createExplorerChartPresenter();
        $rows = [];
        foreach (range(1, 8) as $month) {
            $rows[] = new AnalysisResultRow(
                bucket: sprintf('2024-%02d', $month),
                bucketLabel: sprintf('2024-%02d', $month),
                seriesKey: null,
                seriesLabel: null,
                metricValues: ['allocation_count' => $month],
            );
        }

        $result = new AnalysisRunResult(
            title: 'Allocations over time',
            metricKeys: [AnalysisMetricKey::AllocationCount],
            visualMetricKey: AnalysisMetricKey::AllocationCount,
            rowAxis: AnalysisAxisRef::time(AnalysisDimensionGrain::Month),
            columnAxis: null,
            rows: $rows,
            totals: new AnalysisTotals(grand: ['allocation_count' => 36]),
        );

        $presentation = new PresentationConfig(
            chartType: ChartPresentationType::Bar,
            chartRowLimit: ExplorerChartRowLimit::Top5,
        );
        $specs = $presenter->buildSpecs($result, $presentation);

        self::assertCount(8, $specs['bar']['labels']);
    }

    public function testBuildsBoxPlotSpecForDistributionProfile(): void
    {
        $presenter = $this->createExplorerChartPresenter();
        $result = new AnalysisRunResult(
            title: 'Beds distribution by tier',
            metricKeys: [AnalysisMetricKey::BedsDistribution],
            visualMetricKey: AnalysisMetricKey::BedsDistribution,
            rowAxis: AnalysisAxisRef::breakdown(AnalysisDimensionKey::HospitalTier->value),
            columnAxis: null,
            rows: [
                new AnalysisResultRow(
                    bucket: 'tier_a',
                    bucketLabel: 'Tier A',
                    seriesKey: null,
                    seriesLabel: null,
                    metricValues: ['beds_distribution' => 50.0],
                    boxPlot: new BoxPlotStats(3, 10.0, 20.0, 50.0, 80.0, 100.0),
                ),
            ],
            totals: new AnalysisTotals(grand: ['beds_distribution' => 50.0]),
        );

        $specs = $presenter->buildSpecs($result, new PresentationConfig(chartType: ChartPresentationType::BoxPlot));

        self::assertSame('boxPlot', $specs['box_plot']['chartType']);
        self::assertSame('Tier A', $specs['box_plot']['series'][0]['data'][0]['x']);
        self::assertSame([10.0, 20.0, 50.0, 80.0, 100.0], $specs['box_plot']['series'][0]['data'][0]['y']);
        self::assertSame([
            'stats.analysis_explorer.box_plot.column.distribution_min',
            'stats.analysis_explorer.box_plot.column.distribution_p25',
            'stats.analysis_explorer.box_plot.column.distribution_median',
            'stats.analysis_explorer.box_plot.column.distribution_p75',
            'stats.analysis_explorer.box_plot.column.distribution_max',
        ], $specs['box_plot']['boxLabels']);
    }

    public function testBuildsBoxPlotSpecWithMinutesFormatForTransportTimeProfile(): void
    {
        $presenter = $this->createExplorerChartPresenter();
        $result = new AnalysisRunResult(
            title: 'Transport time distribution by urgency',
            metricKeys: [AnalysisMetricKey::TransportTimeDistribution],
            visualMetricKey: AnalysisMetricKey::TransportTimeDistribution,
            rowAxis: AnalysisAxisRef::breakdown(AnalysisDimensionKey::Urgency->value),
            columnAxis: null,
            rows: [
                new AnalysisResultRow(
                    bucket: '1',
                    bucketLabel: 'Urgent',
                    seriesKey: null,
                    seriesLabel: null,
                    metricValues: ['transport_time_distribution' => 25.0],
                    boxPlot: new BoxPlotStats(5, 10.0, 15.0, 25.0, 35.0, 45.0),
                ),
            ],
            totals: new AnalysisTotals(grand: ['transport_time_distribution' => 25.0]),
        );

        $specs = $presenter->buildSpecs($result, new PresentationConfig(chartType: ChartPresentationType::BoxPlot));

        self::assertSame('minutes', $specs['box_plot']['valueFormat']);
    }

    /**
     * #2995: the chart gets the key of the urgency, not its position, so a missing level does not move the colours.
     */
    public function testNamesTheUrgencyOrGenderOfEachSeriesOrRow(): void
    {
        $presenter = $this->createExplorerChartPresenter();
        $urgency = AnalysisAxisRef::breakdown(AnalysisDimensionKey::Urgency->value);
        $gender = AnalysisAxisRef::breakdown(AnalysisDimensionKey::Gender->value);
        $box = new BoxPlotStats(5, 10.0, 15.0, 25.0, 35.0, 45.0);
        $result = static fn (AnalysisAxisRef $rows, ?AnalysisAxisRef $columns, AnalysisResultRow ...$data): AnalysisRunResult => new AnalysisRunResult(
            title: 'Urgency',
            metricKeys: [AnalysisMetricKey::AllocationCount],
            visualMetricKey: AnalysisMetricKey::AllocationCount,
            rowAxis: $rows,
            columnAxis: $columns,
            rows: array_values($data),
            totals: new AnalysisTotals(grand: ['allocation_count' => 50]),
        );
        $byColumn = $result(
            $gender,
            $urgency,
            new AnalysisResultRow('m', 'Male', '2', 'SC2', ['allocation_count' => 20], $box),
            new AnalysisResultRow('m', 'Male', '3', 'SC3', ['allocation_count' => 30], $box),
        );
        $byRow = $result(
            $urgency,
            null,
            new AnalysisResultRow('3', 'SC3', null, null, ['allocation_count' => 30], $box),
            new AnalysisResultRow('1', 'SC1', null, null, ['allocation_count' => 20], $box),
        );
        $spec = static fn (AnalysisRunResult $run, ChartPresentationType $type): array => $presenter->buildSpecs($run, new PresentationConfig(chartType: $type))[$type->value];

        foreach ([ChartPresentationType::Line, ChartPresentationType::GroupedBar, ChartPresentationType::BoxPlot] as $type) {
            self::assertSame(['urgency-2', 'urgency-3'], array_column($spec($byColumn, $type)['series'], 'colorKey'), $type->value);
        }
        foreach ([ChartPresentationType::Bar, ChartPresentationType::BoxPlot] as $type) {
            self::assertSame(['urgency-3', 'urgency-1'], $spec($byRow, $type)['colorKeys'], $type->value);
        }

        $byGender = $spec($result($gender, null,
            new AnalysisResultRow('2', 'Female', null, null, ['allocation_count' => 30]),
            new AnalysisResultRow('1', 'Male', null, null, ['allocation_count' => 20]),
        ), ChartPresentationType::Bar);
        self::assertSame(['gender-female', 'gender-male'], $byGender['colorKeys']);

        // #3069: the long form for the tooltip, by the label of the axis or the series.
        self::assertSame(['SC2' => 'label.urgency.inpatient', 'SC3' => 'label.urgency.outpatient'], $spec($byColumn, ChartPresentationType::Heatmap)['tooltipLabels']);
        self::assertSame(['SC3' => 'label.urgency.outpatient', 'SC1' => 'label.urgency.emergency'], $spec($byRow, ChartPresentationType::Bar)['tooltipLabels']);
        self::assertArrayNotHasKey('tooltipLabels', $byGender);
    }

    public function testBuildsMultiSeriesBoxPlotSpecForDistributionMatrix(): void
    {
        $presenter = $this->createExplorerChartPresenter();
        $result = new AnalysisRunResult(
            title: 'Transport time by urgency and gender',
            metricKeys: [AnalysisMetricKey::TransportTimeDistribution],
            visualMetricKey: AnalysisMetricKey::TransportTimeDistribution,
            rowAxis: AnalysisAxisRef::breakdown(AnalysisDimensionKey::Urgency->value),
            columnAxis: AnalysisAxisRef::breakdown(AnalysisDimensionKey::Gender->value),
            rows: [
                new AnalysisResultRow(
                    bucket: '1',
                    bucketLabel: 'Urgent',
                    seriesKey: '1',
                    seriesLabel: 'Male',
                    metricValues: ['transport_time_distribution' => 25.0],
                    boxPlot: new BoxPlotStats(5, 10.0, 15.0, 25.0, 35.0, 45.0),
                ),
                new AnalysisResultRow(
                    bucket: '1',
                    bucketLabel: 'Urgent',
                    seriesKey: '2',
                    seriesLabel: 'Female',
                    metricValues: ['transport_time_distribution' => 30.0],
                    boxPlot: new BoxPlotStats(4, 12.0, 18.0, 30.0, 38.0, 48.0),
                ),
            ],
            totals: new AnalysisTotals(grand: ['transport_time_distribution' => 27.5]),
        );

        $specs = $presenter->buildSpecs($result, new PresentationConfig(chartType: ChartPresentationType::BoxPlot));

        self::assertTrue($specs['box_plot']['multiSeries']);
        self::assertCount(2, $specs['box_plot']['series']);
        self::assertSame('Male', $specs['box_plot']['series'][0]['name']);
        self::assertSame('Urgent', $specs['box_plot']['series'][0]['data'][0]['x']);
        self::assertCount(5, $specs['box_plot']['boxLabels']);
    }

    public function testBuildsClinicalResourcesPrevalenceBarSpec(): void
    {
        $presenter = $this->createExplorerChartPresenter();
        $result = new AnalysisRunResult(
            title: 'Clinical resources overview',
            metricKeys: [AnalysisMetricKey::PrevalenceRate],
            visualMetricKey: AnalysisMetricKey::PrevalenceRate,
            rowAxis: AnalysisAxisRef::breakdown(AnalysisDimensionKey::ClinicalResources->value),
            columnAxis: null,
            rows: [
                new AnalysisResultRow(
                    bucket: 'resus',
                    bucketLabel: 'Resuscitation required',
                    seriesKey: null,
                    seriesLabel: null,
                    metricValues: ['prevalence_rate' => 12.5],
                ),
                new AnalysisResultRow(
                    bucket: 'cathlab',
                    bucketLabel: 'Cath lab required',
                    seriesKey: null,
                    seriesLabel: null,
                    metricValues: ['prevalence_rate' => 8.0],
                ),
            ],
            totals: new AnalysisTotals(grand: ['prevalence_rate' => null]),
        );

        $specs = $presenter->buildSpecs($result, new PresentationConfig(chartType: ChartPresentationType::Bar));

        self::assertSame('bar', $specs['bar']['chartType']);
        self::assertSame(['Resuscitation required', 'Cath lab required'], $specs['bar']['labels']);
        self::assertSame([12.5, 8.0], $specs['bar']['values']);
        self::assertTrue($specs['bar']['percentScale']);
    }

    public function testPlotsTheShareWithinEachGroupAsGroupedBars(): void
    {
        // Reference comparison (#1346): A has 3 of 4 cases in X, the others 4 of 8.
        $presenter = $this->createExplorerChartPresenter();
        $row = static fn (string $bucket, string $series, string $label, int $count, float $share): AnalysisResultRow => new AnalysisResultRow(
            bucket: $bucket,
            bucketLabel: $bucket,
            seriesKey: $series,
            seriesLabel: $label,
            metricValues: ['allocation_count' => $count, 'percent_of_series' => $share],
        );
        $result = new AnalysisRunResult(
            title: 'Reference comparison',
            metricKeys: [AnalysisMetricKey::AllocationCount, AnalysisMetricKey::PercentOfSeries],
            visualMetricKey: AnalysisMetricKey::AllocationCount,
            rowAxis: AnalysisAxisRef::breakdown(AnalysisDimensionKey::Indication->value),
            columnAxis: null,
            rows: [
                $row('X', '7', 'Hospital A', 3, 75.0),
                $row('X', 'others', 'Other hospitals in scope', 4, 50.0),
                $row('Y', '7', 'Hospital A', 1, 25.0),
                $row('Y', 'others', 'Other hospitals in scope', 4, 50.0),
            ],
            totals: new AnalysisTotals(grand: ['allocation_count' => 12]),
        );

        // Even a stacked bar chart groups the shares: they add up per group, not per bucket.
        $spec = $presenter->buildSpecs($result, new PresentationConfig(chartType: ChartPresentationType::StackedBar), plotSeriesShare: true)['stacked_bar'];

        self::assertTrue($spec['barGrouped']);
        self::assertTrue($spec['seriesShare']);
        self::assertArrayNotHasKey('stacked', $spec);
        self::assertSame([[75.0, 25.0], [50.0, 50.0]], array_map(static fn (array $series): array => $series['data'], $spec['series']));

        $counts = $presenter->buildSpecs($result, new PresentationConfig(chartType: ChartPresentationType::GroupedBar))['grouped_bar'];
        self::assertArrayNotHasKey('seriesShare', $counts);
        self::assertSame([[3.0, 1.0], [4.0, 4.0]], array_map(static fn (array $series): array => $series['data'], $counts['series']));
    }
}
