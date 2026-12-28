<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\AnalysisExplorer\Application;

use App\Statistics\AnalysisExplorer\Application\ExplorerBoxPlotRowSwitcher;
use App\Statistics\AnalysisExplorer\Domain\AnalysisViewConfig;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisAxisRef;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDataSourceKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDimensionGrain;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisMetricKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\ChartPresentationType;
use App\Statistics\AnalysisExplorer\Domain\PresentationConfig;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\DTO\StatisticsFilterPeriod;
use App\Statistics\Application\DTO\StatisticsFilterScope;
use App\Tests\Statistics\Support\AnalysisExplorerTestSupport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ExplorerBoxPlotRowSwitcherTest extends TestCase
{
    use AnalysisExplorerTestSupport;

    #[DataProvider('columns')]
    public function testABoxPlotWithTimeRowsSwitchesTheRowsAndKeepsTheOtherValues(string $column, string $expectedRow): void
    {
        $switched = $this->switchRows(AnalysisAxisRef::time(AnalysisDimensionGrain::Month), [
            'rowDimension' => 'time',
            'rowGrain' => 'month',
            'columnDimension' => $column,
            'columnGrain' => 'total',
            'metric' => 'transport_time_distribution',
            'filterGender' => '1',
        ]);

        self::assertSame([
            'rowDimension' => $expectedRow,
            'rowGrain' => 'total',
            'columnDimension' => '',
            'columnGrain' => '',
            'metric' => 'transport_time_distribution',
            'filterGender' => '1',
        ], $switched);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function columns(): iterable
    {
        yield 'the column becomes the row' => ['gender', 'gender'];
        yield 'urgency without a column' => ['', 'urgency'];
    }

    public function testTheRowsStayForAMetricThatIsNoBoxPlot(): void
    {
        self::assertNull($this->switchRows(AnalysisAxisRef::time(AnalysisDimensionGrain::Month), [
            'rowDimension' => 'time',
            'metric' => 'allocation_count',
        ]));
    }

    public function testTheRowsStayWhenTheUserAlsoPickedOtherRows(): void
    {
        self::assertNull($this->switchRows(AnalysisAxisRef::time(AnalysisDimensionGrain::Month), [
            'rowDimension' => 'department',
            'metric' => 'transport_time_distribution',
        ]));
    }

    public function testTimeRowsPickedInABoxPlotViewStay(): void
    {
        self::assertNull($this->switchRows(AnalysisAxisRef::breakdown('urgency'), [
            'rowDimension' => 'time',
            'metric' => 'transport_time_distribution',
        ]));
    }

    /**
     * @param array<string, mixed> $submitted
     *
     * @return array<string, mixed>|null
     */
    private function switchRows(AnalysisAxisRef $appliedRows, array $submitted): ?array
    {
        return new ExplorerBoxPlotRowSwitcher($this->createDataSourceCapabilitiesRegistry())->switchRows($submitted, new AnalysisViewConfig(
            dataSourceKey: AnalysisDataSourceKey::Allocations,
            metricKeys: [AnalysisMetricKey::AllocationCount],
            visualMetricKey: AnalysisMetricKey::AllocationCount,
            rowAxis: $appliedRows,
            columnAxis: null,
            statisticsFilter: new StatisticsFilter(StatisticsFilterScope::Public, null, null, StatisticsFilterPeriod::Last12Months),
            presentation: new PresentationConfig(chartType: ChartPresentationType::Bar),
            title: 'Allocations over time',
        ), null);
    }
}
