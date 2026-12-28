<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\AnalysisExplorer\Application;

use App\Statistics\AnalysisExplorer\Application\ExplorerAnalysisFilterPolicy;
use App\Statistics\AnalysisExplorer\Domain\AnalysisViewConfig;
use App\Statistics\AnalysisExplorer\Domain\DataSourceCapabilities;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisAxisRef;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDataSourceKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDimensionGrain;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisMetricKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\ChartPresentationType;
use App\Statistics\AnalysisExplorer\Domain\PresentationConfig;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\DTO\StatisticsFilterPeriod;
use App\Statistics\Application\DTO\StatisticsFilterScope;
use App\Statistics\GenericAnalysis\Domain\DTO\AnalysisFilter;
use App\Statistics\GenericAnalysis\Domain\Enum\AnalysisFilterOperator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\TranslatableMessage;

final class ExplorerAnalysisFilterPolicyTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, string, list<string>}>
     */
    public static function pluginFilters(): iterable
    {
        yield 'offered dimension and bucket' => ['gender', 'stay.class', 'short', ['urgency', 'stay.class']];
        yield 'dimension the viewer is not offered' => ['gender', 'visit.mode', 'walk_in', ['urgency']];
        yield 'unknown bucket' => ['gender', 'stay.class', 'removed', ['urgency']];
        yield 'dimension on the row axis' => ['stay.class', 'stay.class', 'short', ['urgency']];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('pluginFilters')]
    public function testAPluginFilterIsKeptOnlyWhenTheCapabilitiesHoldIt(string $row, string $dimension, string $bucket, array $expected): void
    {
        $config = new AnalysisViewConfig(
            dataSourceKey: AnalysisDataSourceKey::Allocations,
            metricKeys: [AnalysisMetricKey::AllocationCount],
            visualMetricKey: AnalysisMetricKey::AllocationCount,
            rowAxis: AnalysisAxisRef::breakdown($row),
            columnAxis: null,
            statisticsFilter: new StatisticsFilter(StatisticsFilterScope::MyHospitals, null, null, StatisticsFilterPeriod::Last12Months),
            presentation: new PresentationConfig(chartType: ChartPresentationType::Bar),
            title: 'Title',
        );
        $capabilities = new DataSourceCapabilities(
            dataSourceKey: AnalysisDataSourceKey::Allocations,
            dimensions: ['gender', 'stay.class'],
            primaryMetrics: [AnalysisMetricKey::AllocationCount],
            metrics: [AnalysisMetricKey::AllocationCount],
            timeGrains: [AnalysisDimensionGrain::Month],
            chartTypes: [ChartPresentationType::Bar],
            defaultDimension: 'gender',
            defaultMetric: AnalysisMetricKey::AllocationCount,
            defaultTimeGrain: AnalysisDimensionGrain::Month,
            defaultChartType: ChartPresentationType::Bar,
            dimensionCategories: [],
            pluginBuckets: ['stay.class' => ['short' => new TranslatableMessage('short')]],
        );

        $filters = new ExplorerAnalysisFilterPolicy()->sanitizeForConfig($config, [
            new AnalysisFilter('urgency', AnalysisFilterOperator::Equals, 1),
            new AnalysisFilter($dimension, AnalysisFilterOperator::Equals, $bucket),
        ], $capabilities);

        self::assertSame($expected, array_map(static fn (AnalysisFilter $filter): string => $filter->dimensionKey, $filters));
    }
}
