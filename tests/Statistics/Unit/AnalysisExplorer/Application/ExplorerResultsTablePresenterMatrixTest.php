<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\AnalysisExplorer\Application;

use App\Statistics\AnalysisExplorer\Application\DTO\ExplorerValueState;
use App\Statistics\AnalysisExplorer\Domain\AnalysisViewConfig;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisAxisRef;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisResultRow;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisRunResult;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisTotals;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDataSourceKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDimensionGrain;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDimensionKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisMetricKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\ChartPresentationType;
use App\Statistics\AnalysisExplorer\Domain\Enum\TableLayout;
use App\Statistics\AnalysisExplorer\Domain\PresentationConfig;
use App\Statistics\Application\TimeSeries\TimeSeriesDataLevel;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Contracts\Translation\TranslatorInterface;

final class ExplorerResultsTablePresenterMatrixTest extends ExplorerResultsTablePresenterTestCase
{
    public function testCreateBuildsEmptyTableFromResultWithoutRows(): void
    {
        $translator = $this->stubExplorerTranslator([
            ['stats.analysis_explorer.dimension.year', [], 'statistics', null, 'Year'],
            ['stats.analysis_explorer.metric.allocation_count', [], 'statistics', null, 'Allocations'],
        ]);

        $presenter = $this->createExplorerResultsTablePresenter($translator);
        $viewConfig = new AnalysisViewConfig(
            dataSourceKey: AnalysisDataSourceKey::Allocations,
            metricKeys: [AnalysisMetricKey::AllocationCount],
            visualMetricKey: AnalysisMetricKey::AllocationCount,
            rowAxis: AnalysisAxisRef::time(AnalysisDimensionGrain::Year),
            columnAxis: null,
            statisticsFilter: $this->publicStatisticsFilter(),
            presentation: new PresentationConfig(chartType: ChartPresentationType::Bar),
            title: 'Allocations over time',
        );

        $table = $presenter->create(
            $viewConfig,
            new AnalysisRunResult(
                title: 'Allocations over time',
                metricKeys: [AnalysisMetricKey::AllocationCount],
                visualMetricKey: AnalysisMetricKey::AllocationCount,
                rowAxis: AnalysisAxisRef::time(AnalysisDimensionGrain::Year),
                columnAxis: null,
                rows: [],
                totals: new AnalysisTotals(grand: ['allocation_count' => 0]),
            ),
        );

        self::assertFalse($table->hasData());
        self::assertSame('0', $table->formattedTotals['allocation_count']);
        self::assertCount(0, $table->rows);
    }

    public function testAMonthWithoutDataHasNoRowTotalAndAnIncompleteOneIsMarked(): void
    {
        $table = $this->createExplorerResultsTablePresenter($this->stubExplorerTranslator([
            ['stats.analysis_explorer.dimension.calendar_month', [], 'statistics', null, 'Month'],
            ['stats.analysis_explorer.dimension.gender', [], 'statistics', null, 'Gender'],
            ['stats.analysis_explorer.metric.allocation_count', [], 'statistics', null, 'Allocations'],
        ]))->create(new AnalysisViewConfig(
            dataSourceKey: AnalysisDataSourceKey::Allocations,
            metricKeys: [AnalysisMetricKey::AllocationCount],
            visualMetricKey: AnalysisMetricKey::AllocationCount,
            rowAxis: AnalysisAxisRef::time(AnalysisDimensionGrain::CalendarMonth),
            columnAxis: AnalysisAxisRef::breakdown(AnalysisDimensionKey::Gender->value),
            statisticsFilter: $this->publicStatisticsFilter(),
            presentation: new PresentationConfig(chartType: ChartPresentationType::GroupedBar, tableLayout: TableLayout::Matrix),
            title: 'T',
        ), new AnalysisRunResult(
            title: 'T',
            metricKeys: [AnalysisMetricKey::AllocationCount],
            visualMetricKey: AnalysisMetricKey::AllocationCount,
            rowAxis: AnalysisAxisRef::time(AnalysisDimensionGrain::CalendarMonth),
            columnAxis: AnalysisAxisRef::breakdown(AnalysisDimensionKey::Gender->value),
            rows: [
                new AnalysisResultRow('202401', 'Jan 2024', '1', 'One', ['allocation_count' => 4]),
                new AnalysisResultRow('202402', 'Feb 2024', '1', 'One', ['allocation_count' => null]),
            ],
            totals: new AnalysisTotals(grand: ['allocation_count' => 4]),
            dataLevels: ['202401' => TimeSeriesDataLevel::Partial, '202402' => TimeSeriesDataLevel::Missing],
        ));

        self::assertSame([true, false], [$table->rows[0]->incomplete, $table->rows[1]->incomplete]);
        self::assertSame(['202401', '202402'], [$table->rows[0]->sortValue, $table->rows[1]->sortValue]);
        self::assertSame(['4', ExplorerValueState::Missing], [$table->rows[0]->formattedRowTotal, $table->rows[1]->formattedRowTotal]);
    }

    public function testCreateBuildsPivotTableForSeriesResult(): void
    {
        $translator = $this->stubExplorerTranslator([
            ['stats.analysis_explorer.dimension.month', [], 'statistics', null, 'Month'],
            ['stats.analysis_explorer.dimension.gender', [], 'statistics', null, 'Gender'],
            ['stats.analysis_explorer.metric.allocation_count', [], 'statistics', null, 'Allocations'],
        ]);

        $presenter = $this->createExplorerResultsTablePresenter($translator);
        $viewConfig = new AnalysisViewConfig(
            dataSourceKey: AnalysisDataSourceKey::Allocations,
            metricKeys: [AnalysisMetricKey::AllocationCount],
            visualMetricKey: AnalysisMetricKey::AllocationCount,
            rowAxis: AnalysisAxisRef::time(AnalysisDimensionGrain::Month),
            columnAxis: AnalysisAxisRef::breakdown(AnalysisDimensionKey::Gender->value),
            statisticsFilter: $this->publicStatisticsFilter(),
            presentation: new PresentationConfig(
                chartType: ChartPresentationType::GroupedBar,
                tableLayout: TableLayout::Matrix,
            ),
            title: 'Allocations by gender over time',
        );

        $table = $presenter->create(
            $viewConfig,
            new AnalysisRunResult(
                title: 'Allocations by gender over time',
                metricKeys: [AnalysisMetricKey::AllocationCount],
                visualMetricKey: AnalysisMetricKey::AllocationCount,
                rowAxis: AnalysisAxisRef::time(AnalysisDimensionGrain::Month),
                columnAxis: AnalysisAxisRef::breakdown(AnalysisDimensionKey::Gender->value),
                rows: [
                    new AnalysisResultRow(
                        bucket: '6',
                        bucketLabel: 'Jun',
                        seriesKey: '1',
                        seriesLabel: 'Male',
                        metricValues: ['allocation_count' => 4],
                    ),
                    new AnalysisResultRow(
                        bucket: '6',
                        bucketLabel: 'Jun',
                        seriesKey: '2',
                        seriesLabel: 'Female',
                        metricValues: ['allocation_count' => 2],
                    ),
                ],
                totals: new AnalysisTotals(grand: ['allocation_count' => 6]),
            ),
        );

        self::assertTrue($table->hasSeries);
        self::assertSame(['Male', 'Female'], $table->seriesLabels);
        self::assertCount(1, $table->rows);
        self::assertSame('6', $table->rows[0]->sortValue, 'The table sorts seasonal months by the calendar, not by name.');
        self::assertSame(6.0, $table->rows[0]->rowTotal);
        self::assertSame(4.0, $table->rows[0]->seriesValues['Male']);
        self::assertSame('4', $table->rows[0]->formattedSeriesValues['Male']);
        self::assertSame('2', $table->rows[0]->formattedSeriesValues['Female']);
        self::assertSame('6', $table->formattedGrandTotal);
    }

    /**
     * #3112: the first row has no case at 1 o'clock, so the rows name the hours as 5, 1, 12.
     */
    #[TestWith([TableLayout::Matrix])]
    #[TestWith([TableLayout::MatrixMetricsAsRows])]
    public function testColumnsKeepTheOrderOfTheDimension(TableLayout $layout): void
    {
        $translator = self::createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnArgument(0);
        $presenter = $this->createExplorerResultsTablePresenter($translator);
        $rows = AnalysisAxisRef::breakdown(AnalysisDimensionKey::Weekday->value);
        $columns = AnalysisAxisRef::breakdown(AnalysisDimensionKey::Hour->value);

        $table = $presenter->create(
            new AnalysisViewConfig(
                dataSourceKey: AnalysisDataSourceKey::Allocations,
                metricKeys: [AnalysisMetricKey::AllocationCount],
                visualMetricKey: AnalysisMetricKey::AllocationCount,
                rowAxis: $rows,
                columnAxis: $columns,
                statisticsFilter: $this->publicStatisticsFilter(),
                presentation: new PresentationConfig(chartType: ChartPresentationType::Heatmap, tableLayout: $layout),
                title: 'Allocations by weekday and hour',
            ),
            new AnalysisRunResult(
                title: 'Allocations by weekday and hour',
                metricKeys: [AnalysisMetricKey::AllocationCount],
                visualMetricKey: AnalysisMetricKey::AllocationCount,
                rowAxis: $rows,
                columnAxis: $columns,
                rows: [
                    new AnalysisResultRow('1', 'Monday', '5', '5 h', ['allocation_count' => 20]),
                    new AnalysisResultRow('2', 'Tuesday', '1', '1 h', ['allocation_count' => 30]),
                    new AnalysisResultRow('2', 'Tuesday', '12', '12 h', ['allocation_count' => 40]),
                ],
                totals: new AnalysisTotals(grand: ['allocation_count' => 90]),
                columnKeys: ['0', '1', '5', '12'],
            ),
        );

        self::assertSame(['1 h', '5 h', '12 h'], $table->seriesLabels);
        self::assertSame(['1 h' => '0', '5 h' => '20', '12 h' => '0'], $table->rows[0]->formattedSeriesValues);
    }

    public function testHiddenCellsShowTheirTextAndTheTotalsStay(): void
    {
        // #1859: Male 4 is hidden ("< 10") and Female 12 as complement; the row total of 16 comes from the stored
        // totals, not from the shown cells.
        $presenter = $this->createExplorerResultsTablePresenter($this->stubExplorerTranslator([
            ['stats.analysis_explorer.dimension.month', [], 'statistics', null, 'Month'],
            ['stats.analysis_explorer.dimension.gender', [], 'statistics', null, 'Gender'],
            ['stats.analysis_explorer.metric.allocation_count', [], 'statistics', null, 'Allocations'],
        ]));
        $viewConfig = new AnalysisViewConfig(
            dataSourceKey: AnalysisDataSourceKey::Allocations,
            metricKeys: [AnalysisMetricKey::AllocationCount],
            visualMetricKey: AnalysisMetricKey::AllocationCount,
            rowAxis: AnalysisAxisRef::time(AnalysisDimensionGrain::Month),
            columnAxis: AnalysisAxisRef::breakdown(AnalysisDimensionKey::Gender->value),
            statisticsFilter: $this->publicStatisticsFilter(),
            presentation: new PresentationConfig(chartType: ChartPresentationType::GroupedBar, tableLayout: TableLayout::Matrix),
            title: 'Allocations by gender over time',
        );

        $table = $presenter->create($viewConfig, new AnalysisRunResult(
            title: 'Allocations by gender over time',
            metricKeys: [AnalysisMetricKey::AllocationCount],
            visualMetricKey: AnalysisMetricKey::AllocationCount,
            rowAxis: AnalysisAxisRef::time(AnalysisDimensionGrain::Month),
            columnAxis: AnalysisAxisRef::breakdown(AnalysisDimensionKey::Gender->value),
            rows: [
                new AnalysisResultRow('2024-06', 'Jun 2024', 'm', 'Male', ['allocation_count' => null]),
                new AnalysisResultRow('2024-06', 'Jun 2024', 'f', 'Female', ['allocation_count' => null]),
            ],
            totals: new AnalysisTotals(
                grand: ['allocation_count' => 16],
                byRow: ['2024-06' => ['allocation_count' => 16]],
                byColumn: ['m' => ['allocation_count' => 4], 'f' => ['allocation_count' => 12]],
            ),
            suppressedLabels: [
                AnalysisRunResult::cellKey('2024-06', 'm') => [AnalysisRunResult::ALL_METRICS => '< 10'],
                AnalysisRunResult::cellKey('2024-06', 'f') => [AnalysisRunResult::ALL_METRICS => 'hidden'],
                AnalysisRunResult::cellKey(AnalysisRunResult::TOTAL, 'm') => [AnalysisRunResult::ALL_METRICS => '< 10'],
            ],
        ));

        self::assertSame('< 10', $table->rows[0]->formattedSeriesValues['Male']);
        self::assertSame('hidden', $table->rows[0]->formattedSeriesValues['Female']);
        self::assertSame('16', $table->rows[0]->formattedRowTotal);
        self::assertSame('< 10', $table->formattedSeriesTotals['Male']);
        self::assertSame('12', $table->formattedSeriesTotals['Female']);
        self::assertSame('16', $table->formattedGrandTotal);
        self::assertTrue($table->hasSuppressedCells);
    }

    public function testCreateShowsRowPercentInMatrixTable(): void
    {
        $translator = $this->stubExplorerTranslator([
            ['stats.analysis_explorer.dimension.month', [], 'statistics', null, 'Month'],
            ['stats.analysis_explorer.dimension.gender', [], 'statistics', null, 'Gender'],
            ['stats.analysis_explorer.metric.allocation_count', [], 'statistics', null, 'Allocations'],
        ]);

        $presenter = $this->createExplorerResultsTablePresenter($translator);
        $viewConfig = new AnalysisViewConfig(
            dataSourceKey: AnalysisDataSourceKey::Allocations,
            metricKeys: [AnalysisMetricKey::AllocationCount, AnalysisMetricKey::PercentOfTotal],
            visualMetricKey: AnalysisMetricKey::AllocationCount,
            rowAxis: AnalysisAxisRef::time(AnalysisDimensionGrain::Month),
            columnAxis: AnalysisAxisRef::breakdown(AnalysisDimensionKey::Gender->value),
            statisticsFilter: $this->publicStatisticsFilter(),
            presentation: new PresentationConfig(
                chartType: ChartPresentationType::GroupedBar,
                tableLayout: TableLayout::Matrix,
            ),
            title: 'Allocations by gender over time',
        );

        $table = $presenter->create(
            $viewConfig,
            new AnalysisRunResult(
                title: 'Allocations by gender over time',
                metricKeys: [AnalysisMetricKey::AllocationCount, AnalysisMetricKey::PercentOfTotal],
                visualMetricKey: AnalysisMetricKey::AllocationCount,
                rowAxis: AnalysisAxisRef::time(AnalysisDimensionGrain::Month),
                columnAxis: AnalysisAxisRef::breakdown(AnalysisDimensionKey::Gender->value),
                rows: [
                    new AnalysisResultRow(
                        bucket: '2024-06',
                        bucketLabel: 'Jun 2024',
                        seriesKey: '1',
                        seriesLabel: 'Male',
                        metricValues: ['allocation_count' => 4],
                    ),
                    new AnalysisResultRow(
                        bucket: '2024-06',
                        bucketLabel: 'Jun 2024',
                        seriesKey: '2',
                        seriesLabel: 'Female',
                        metricValues: ['allocation_count' => 2],
                    ),
                ],
                totals: new AnalysisTotals(grand: ['allocation_count' => 6]),
            ),
        );

        self::assertTrue($table->showPercentOfTotal);
        self::assertTrue($table->isClientSortable());
        self::assertSame(4.0, $table->rows[0]->seriesValues['Male']);
        self::assertSame("66,67\u{00A0}%", $table->rows[0]->formattedSeriesPercentValues['Male']);
        self::assertSame("33,33\u{00A0}%", $table->rows[0]->formattedSeriesPercentValues['Female']);
        self::assertSame("100\u{00A0}%", $table->rows[0]->formattedRowTotalPercent);
    }

    public function testMatrixTableOmitsSummedTotalsForRateMetrics(): void
    {
        $translator = $this->stubExplorerTranslator([
            ['stats.analysis_explorer.dimension.month', [], 'statistics', null, 'Month'],
            ['stats.analysis_explorer.dimension.gender', [], 'statistics', null, 'Gender'],
            ['stats.analysis_explorer.metric.resus_rate', [], 'statistics', null, 'Resuscitation rate'],
        ]);

        $presenter = $this->createExplorerResultsTablePresenter($translator);
        $viewConfig = new AnalysisViewConfig(
            dataSourceKey: AnalysisDataSourceKey::Allocations,
            metricKeys: [AnalysisMetricKey::ResusRate],
            visualMetricKey: AnalysisMetricKey::ResusRate,
            rowAxis: AnalysisAxisRef::time(AnalysisDimensionGrain::Month),
            columnAxis: AnalysisAxisRef::breakdown(AnalysisDimensionKey::Gender->value),
            statisticsFilter: $this->publicStatisticsFilter(),
            presentation: new PresentationConfig(
                chartType: ChartPresentationType::GroupedBar,
                tableLayout: TableLayout::Matrix,
            ),
            title: 'Resuscitation rate by gender over time',
        );

        $table = $presenter->create(
            $viewConfig,
            new AnalysisRunResult(
                title: 'Resuscitation rate by gender over time',
                metricKeys: [AnalysisMetricKey::ResusRate],
                visualMetricKey: AnalysisMetricKey::ResusRate,
                rowAxis: AnalysisAxisRef::time(AnalysisDimensionGrain::Month),
                columnAxis: AnalysisAxisRef::breakdown(AnalysisDimensionKey::Gender->value),
                rows: [
                    new AnalysisResultRow(
                        bucket: '2024-06',
                        bucketLabel: 'Jun 2024',
                        seriesKey: '1',
                        seriesLabel: 'Male',
                        metricValues: ['resus_rate' => 10.0],
                    ),
                    new AnalysisResultRow(
                        bucket: '2024-06',
                        bucketLabel: 'Jun 2024',
                        seriesKey: '2',
                        seriesLabel: 'Female',
                        metricValues: ['resus_rate' => 20.0],
                    ),
                ],
                totals: new AnalysisTotals(grand: ['resus_rate' => null]),
            ),
        );

        self::assertFalse($table->showPercentOfTotal);
        self::assertSame("10\u{00A0}%", $table->rows[0]->formattedSeriesValues['Male']);
        self::assertSame("20\u{00A0}%", $table->rows[0]->formattedSeriesValues['Female']);
        self::assertSame(ExplorerValueState::Missing, $table->rows[0]->formattedRowTotal);
        self::assertSame(0.0, $table->rows[0]->rowTotal);
        self::assertSame(ExplorerValueState::Missing, $table->formattedSeriesTotals['Male']);
        self::assertSame(ExplorerValueState::Missing, $table->formattedSeriesTotals['Female']);
        self::assertSame(ExplorerValueState::Missing, $table->formattedGrandTotal);
        self::assertSame(ExplorerValueState::Missing, $table->formattedTotals['resus_rate']);
    }
}
