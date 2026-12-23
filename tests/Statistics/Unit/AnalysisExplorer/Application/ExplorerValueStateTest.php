<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\AnalysisExplorer\Application;

use App\Statistics\AnalysisExplorer\Application\DTO\ExplorerResultsTableViewModel;
use App\Statistics\AnalysisExplorer\Application\DTO\ExplorerValueState;
use App\Statistics\AnalysisExplorer\Domain\AnalysisViewConfig;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisAxisRef;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisResultRow;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisRunResult;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisTotals;
use App\Statistics\AnalysisExplorer\Domain\DTO\BoxPlotStats;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDataSourceKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDimensionKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisMetricKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\ChartPresentationType;
use App\Statistics\AnalysisExplorer\Domain\Enum\TableLayout;
use App\Statistics\AnalysisExplorer\Domain\PresentationConfig;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A value that does not exist is not 0 (#2996). Department A has male cases only, B has both. The male rate of B is
 * not recorded, and the female rate of B is hidden.
 */
final class ExplorerValueStateTest extends ExplorerResultsTablePresenterTestCase
{
    public function testAMatrixTellsZeroMissingNotApplicableAndHiddenApart(): void
    {
        $counts = $this->table(AnalysisMetricKey::AllocationCount);
        self::assertSame(['Male' => '20', 'Female' => '0'], $counts->rows[0]->formattedSeriesValues);

        $rates = $this->table(AnalysisMetricKey::ResusRate);
        self::assertSame(['Male' => '0 %', 'Female' => ExplorerValueState::NotApplicable], $rates->rows[0]->formattedSeriesValues);
        self::assertSame(['Male' => ExplorerValueState::Missing, 'Female' => '< 10'], $rates->rows[1]->formattedSeriesValues);
        self::assertNull($rates->rows[0]->seriesValues['Female']);
    }

    public function testMetricsAsRowsUseTheSameStates(): void
    {
        $rows = $this->table(AnalysisMetricKey::ResusRate, TableLayout::MatrixMetricsAsRows)->rows;

        self::assertSame('0', $rows[0]->formattedSeriesValues['Female']);
        self::assertSame(ExplorerValueState::NotApplicable, $rows[1]->formattedSeriesValues['Female']);
        self::assertSame(['Male' => ExplorerValueState::Missing, 'Female' => '< 10'], $rows[3]->formattedSeriesValues);
    }

    public function testChartsLeaveAGapAndNameTheReason(): void
    {
        $presenter = $this->createExplorerChartPresenter();

        $bar = $presenter->buildSpecs($this->runResult(AnalysisMetricKey::ResusRate), new PresentationConfig(chartType: ChartPresentationType::GroupedBar))['grouped_bar'];
        self::assertSame([0.0, null], $bar['series'][0]['data']);
        self::assertSame([null, 'stats.data_state.missing.label'], $bar['series'][0]['absentLabels']);
        self::assertSame([null, null], $bar['series'][1]['data']);
        self::assertSame(['stats.data_state.not_applicable.label', null], $bar['series'][1]['absentLabels']);
        self::assertSame([null, '< 10'], $bar['series'][1]['suppressedLabels']);

        $heatmap = $presenter->buildSpecs($this->runResult(AnalysisMetricKey::ResusRate), new PresentationConfig(chartType: ChartPresentationType::Heatmap))['heatmap'];
        self::assertSame([[0.0, null], [null, null]], $heatmap['matrix']);
        self::assertSame([[null, 'stats.data_state.not_applicable.label'], ['stats.data_state.missing.label', null]], $heatmap['absentLabels']);

        $counts = $presenter->buildSpecs($this->runResult(AnalysisMetricKey::AllocationCount), new PresentationConfig(chartType: ChartPresentationType::Heatmap))['heatmap'];
        self::assertSame([20.0, 0.0], $counts['matrix'][0]);
    }

    public function testASharePerHiddenTotalIsLeftOutInsteadOfNotApplicable(): void
    {
        $grand = AnalysisRunResult::cellKey(AnalysisRunResult::TOTAL, AnalysisRunResult::TOTAL);
        $rows = [new AnalysisResultRow('1', 'A', null, null, ['allocation_count' => 20])];
        $result = static fn (?int $total, array $labels): AnalysisRunResult => new AnalysisRunResult(
            title: 'T',
            metricKeys: [AnalysisMetricKey::AllocationCount],
            visualMetricKey: AnalysisMetricKey::AllocationCount,
            rowAxis: AnalysisAxisRef::breakdown(AnalysisDimensionKey::Department->value),
            columnAxis: null,
            rows: $rows,
            totals: new AnalysisTotals(grand: ['allocation_count' => $total]),
            suppressedLabels: $labels,
        );
        $config = $this->config(AnalysisMetricKey::AllocationCount, TableLayout::Flat, [AnalysisMetricKey::AllocationCount, AnalysisMetricKey::PercentOfTotal], false);
        $presenter = $this->createExplorerResultsTablePresenter($this->stateTranslator());

        $hidden = $presenter->create($config, $result(null, [$grand => [AnalysisRunResult::ALL_METRICS => '< 10']]));
        self::assertSame('', $hidden->rows[0]->formattedMetricPercentValues['allocation_count']);

        $noCases = $presenter->create($config, $result(0, []));
        self::assertSame(ExplorerValueState::NotApplicable, $noCases->rows[0]->formattedMetricPercentValues['allocation_count']);
    }

    public function testMinimumAndMaximumRemovedFromABoxPlotAreHiddenNotMissing(): void
    {
        $metric = AnalysisMetricKey::BedsDistribution;
        $table = $this->createExplorerResultsTablePresenter($this->stateTranslator())->create(
            $this->config($metric, TableLayout::Flat, [$metric], false),
            new AnalysisRunResult(
                title: 'T',
                metricKeys: [$metric],
                visualMetricKey: $metric,
                rowAxis: AnalysisAxisRef::breakdown(AnalysisDimensionKey::Department->value),
                columnAxis: null,
                rows: [
                    new AnalysisResultRow('1', 'A', null, null, [], new BoxPlotStats(12, null, 100.0, 200.0, 300.0, null)),
                    new AnalysisResultRow('2', 'B', null, null, []),
                ],
                totals: new AnalysisTotals([]),
            ),
        );

        self::assertSame('hidden', $table->rows[0]->formattedMetricValues['distribution_min']);
        self::assertSame('hidden', $table->rows[0]->formattedMetricValues['distribution_max']);
        self::assertSame(ExplorerValueState::Missing, $table->rows[1]->formattedMetricValues['distribution_median']);
    }

    private function table(AnalysisMetricKey $visual, TableLayout $layout = TableLayout::Matrix): ExplorerResultsTableViewModel
    {
        return $this->createExplorerResultsTablePresenter($this->stateTranslator())->create(
            $this->config($visual, $layout, [AnalysisMetricKey::AllocationCount, AnalysisMetricKey::ResusRate], true),
            $this->runResult($visual),
        );
    }

    /**
     * @param list<AnalysisMetricKey> $metricKeys
     */
    private function config(AnalysisMetricKey $visual, TableLayout $layout, array $metricKeys, bool $byGender): AnalysisViewConfig
    {
        return new AnalysisViewConfig(
            dataSourceKey: AnalysisDataSourceKey::Allocations,
            metricKeys: $metricKeys,
            visualMetricKey: $visual,
            rowAxis: AnalysisAxisRef::breakdown(AnalysisDimensionKey::Department->value),
            columnAxis: $byGender ? AnalysisAxisRef::breakdown(AnalysisDimensionKey::Gender->value) : null,
            statisticsFilter: $this->publicStatisticsFilter(),
            presentation: new PresentationConfig(chartType: ChartPresentationType::Bar, tableLayout: $layout),
            title: 'T',
        );
    }

    private function runResult(AnalysisMetricKey $visual): AnalysisRunResult
    {
        return new AnalysisRunResult(
            title: 'T',
            metricKeys: [AnalysisMetricKey::AllocationCount, AnalysisMetricKey::ResusRate],
            visualMetricKey: $visual,
            rowAxis: AnalysisAxisRef::breakdown(AnalysisDimensionKey::Department->value),
            columnAxis: AnalysisAxisRef::breakdown(AnalysisDimensionKey::Gender->value),
            rows: [
                new AnalysisResultRow('1', 'A', 'm', 'Male', ['allocation_count' => 20, 'resus_rate' => 0.0]),
                new AnalysisResultRow('2', 'B', 'm', 'Male', ['allocation_count' => 30, 'resus_rate' => null]),
                new AnalysisResultRow('2', 'B', 'f', 'Female', ['allocation_count' => 40, 'resus_rate' => null]),
            ],
            totals: new AnalysisTotals(grand: ['allocation_count' => 90]),
            suppressedLabels: [AnalysisRunResult::cellKey('2', 'f') => ['resus_rate' => '< 10']],
        );
    }

    private function stateTranslator(): TranslatorInterface
    {
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(
            static fn (string $id): string => 'stats.cell_suppression.complementary' === $id ? 'hidden' : $id,
        );

        return $translator;
    }
}
