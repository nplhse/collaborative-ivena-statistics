<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\AnalysisExplorer;

use App\Statistics\AnalysisExplorer\Application\DefaultAnalysisViewFactory;
use App\Statistics\AnalysisExplorer\Application\ExplorerConfigMapper;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisAxisRef;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDataSourceKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDimensionGrain;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDimensionKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisMetricKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\ChartPresentationType;
use App\Statistics\AnalysisExplorer\Domain\Enum\ExplorerChartRowLimit;
use App\Statistics\AnalysisExplorer\Domain\Enum\TableLayout;
use App\Statistics\AnalysisExplorer\Domain\Exception\InvalidExplorerConfigException;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\DTO\StatisticsFilterPeriod;
use App\Statistics\Application\DTO\StatisticsFilterScope;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class ExplorerConfigMapperTest extends KernelTestCase
{
    public function testFilterToStateArrayRoundTrip(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $filter = new StatisticsFilter(
            scope: StatisticsFilterScope::Public,
            hospitalId: null,
            cohortType: null,
            period: StatisticsFilterPeriod::Last12Months,
        );

        $config = $container->get(DefaultAnalysisViewFactory::class)->createDefault($filter);
        $mapper = $container->get(ExplorerConfigMapper::class);

        $state = $mapper->toStateArray($config);
        $restored = $mapper->viewConfigFromState($state, null);

        self::assertSame(5, $state['schemaVersion']);
        self::assertSame($config->title, $restored->title);
        self::assertSame($config->dataSourceKey, $restored->dataSourceKey);
        self::assertSame($config->metricKeys, $restored->metricKeys);
        self::assertSame($config->visualMetricKey, $restored->visualMetricKey);
        self::assertSame($config->rowAxis->dimensionKey, $restored->rowAxis->dimensionKey);
        self::assertSame($config->rowAxis->resolvedGrain(), $restored->rowAxis->resolvedGrain());
        self::assertSame($config->presentation->chartType, $restored->presentation->chartType);
        self::assertSame(ExplorerChartRowLimit::All, $restored->presentation->chartRowLimit);
        self::assertSame($config->statisticsFilter->scope, $restored->statisticsFilter->scope);
        self::assertSame($config->statisticsFilter->period, $restored->statisticsFilter->period);
        self::assertSame([], $restored->filters);
    }

    public function testFilterRoundTripInStateArray(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $filter = new StatisticsFilter(
            scope: StatisticsFilterScope::Public,
            hospitalId: null,
            cohortType: null,
            period: StatisticsFilterPeriod::Last12Months,
        );

        $config = $container->get(DefaultAnalysisViewFactory::class)->createDefault($filter)
            ->withFilters([
                new \App\Statistics\GenericAnalysis\Domain\DTO\AnalysisFilter(
                    dimensionKey: 'urgency',
                    operator: \App\Statistics\GenericAnalysis\Domain\Enum\AnalysisFilterOperator::Equals,
                    value: 1,
                ),
            ]);
        $mapper = $container->get(ExplorerConfigMapper::class);

        $state = $mapper->toStateArray($config);
        self::assertCount(1, $state['query']['filters'] ?? []);
        self::assertSame('urgency', $state['query']['filters'][0]['dimensionKey']);

        $restored = $mapper->viewConfigFromState($state, null);
        self::assertCount(1, $restored->filters);
        self::assertSame('urgency', $restored->filters[0]->dimensionKey);
    }

    public function testBuildViewConfigMergesFilterAndPreferences(): void
    {
        self::bootKernel();
        $mapper = self::getContainer()->get(ExplorerConfigMapper::class);
        $viewFactory = self::getContainer()->get(DefaultAnalysisViewFactory::class);

        $filter = new StatisticsFilter(
            scope: StatisticsFilterScope::Public,
            hospitalId: null,
            cohortType: null,
            period: StatisticsFilterPeriod::Year,
            referenceYear: 2024,
        );
        $defaultConfig = $viewFactory->createDefault($filter);

        $config = $mapper->buildViewConfig(
            $mapper->filterToStateArray($filter),
            $mapper->viewPreferencesToStateArray(
                $defaultConfig->withPresentation(new \App\Statistics\AnalysisExplorer\Domain\PresentationConfig(chartType: ChartPresentationType::Line)),
            ),
            null,
        );

        self::assertSame(StatisticsFilterPeriod::Year, $config->statisticsFilter->period);
        self::assertSame(ChartPresentationType::Line, $config->presentation->chartType);
    }

    public function testStateArrayPreservesAxesAndChartType(): void
    {
        self::bootKernel();
        $mapper = self::getContainer()->get(ExplorerConfigMapper::class);
        $viewFactory = self::getContainer()->get(DefaultAnalysisViewFactory::class);

        $config = $viewFactory->createDefault(new StatisticsFilter(
            scope: StatisticsFilterScope::Public,
            hospitalId: null,
            cohortType: null,
            period: StatisticsFilterPeriod::Last12Months,
        ))
            ->withAxes(AnalysisAxisRef::time(AnalysisDimensionGrain::Year), null)
            ->withPresentation(new \App\Statistics\AnalysisExplorer\Domain\PresentationConfig(chartType: ChartPresentationType::Line));

        $state = $mapper->toStateArray($config);
        self::assertSame('year', $state['query']['rows']['grain']);
        self::assertSame('line', $state['presentation']['chartType']);

        $restored = $mapper->viewConfigFromState($state, null);
        self::assertSame(AnalysisDimensionGrain::Year, $restored->rowAxis->resolvedGrain());
        self::assertSame(ChartPresentationType::Line, $restored->presentation->chartType);
    }

    public function testTheStateCarriesTheMeasureAndAViewerWithoutItGetsTheDefaultMetric(): void
    {
        self::bootKernel();
        $mapper = self::getContainer()->get(ExplorerConfigMapper::class);
        $viewFactory = self::getContainer()->get(DefaultAnalysisViewFactory::class);

        $config = $viewFactory->createDefault(new StatisticsFilter(
            scope: StatisticsFilterScope::Public,
            hospitalId: null,
            cohortType: null,
            period: StatisticsFilterPeriod::Last12Months,
        ))
            ->withMetrics([AnalysisMetricKey::MeasureDistribution], AnalysisMetricKey::MeasureDistribution)
            ->withMeasure('inpatient_stay.length_of_stay');

        $state = $mapper->toStateArray($config);
        self::assertSame('measure_distribution', $state['query']['visualMetric']);
        self::assertSame('inpatient_stay.length_of_stay', $state['query']['measure']);

        $restored = $mapper->viewConfigFromState($state, null);
        self::assertSame(AnalysisMetricKey::AllocationCount, $restored->visualMetricKey);
        self::assertNull($restored->measureKey);
    }

    public function testStateRoundTripPreservesGenderOverTimeAxes(): void
    {
        self::bootKernel();
        $mapper = self::getContainer()->get(ExplorerConfigMapper::class);
        $viewFactory = self::getContainer()->get(DefaultAnalysisViewFactory::class);

        $config = $viewFactory->createDefault(new StatisticsFilter(
            scope: StatisticsFilterScope::Public,
            hospitalId: null,
            cohortType: null,
            period: StatisticsFilterPeriod::Last12Months,
        ))
            ->withAxes(
                AnalysisAxisRef::time(AnalysisDimensionGrain::Month),
                AnalysisAxisRef::breakdown(AnalysisDimensionKey::Gender->value),
            )
            ->withPresentation(new \App\Statistics\AnalysisExplorer\Domain\PresentationConfig(
                chartType: ChartPresentationType::GroupedBar,
                tableLayout: TableLayout::Matrix,
            ));

        $state = $mapper->toStateArray($config);
        $restored = $mapper->viewConfigFromState($state, null);

        self::assertSame(AnalysisDimensionKey::Time->value, $restored->rowAxis->dimensionKey);
        self::assertSame(AnalysisDimensionGrain::Month, $restored->rowAxis->resolvedGrain());
        self::assertSame(AnalysisDimensionKey::Gender->value, $restored->columnAxis?->dimensionKey);
        self::assertSame(ChartPresentationType::GroupedBar, $restored->presentation->chartType);
    }

    public function testLegacyGenderStateWithoutGrainNormalizesToTotal(): void
    {
        self::bootKernel();
        $mapper = self::getContainer()->get(ExplorerConfigMapper::class);

        $config = $mapper->viewConfigFromState([
            'schemaVersion' => 2,
            'dataSource' => 'allocations',
            'query' => [
                'scope' => ['group' => 'public', 'detail' => null],
                'period' => ['type' => 'last_12_months', 'year' => null, 'quarter' => null, 'month' => null],
                'metrics' => ['allocation_count'],
                'visualMetric' => 'allocation_count',
                'dimension' => 'gender',
                'grain' => null,
            ],
            'presentation' => ['mode' => 'chart', 'chartType' => 'bar'],
            'title' => 'Allocations by gender',
        ], null);

        self::assertSame(AnalysisDimensionKey::Gender->value, $config->rowAxis->dimensionKey);
        self::assertSame(AnalysisDimensionGrain::Total, $config->rowAxis->resolvedGrain());
        self::assertNull($config->columnAxis);
    }

    public function testLegacySingularMetricUpgradesToMetricsArray(): void
    {
        self::bootKernel();
        $mapper = self::getContainer()->get(ExplorerConfigMapper::class);

        $config = $mapper->viewConfigFromState([
            'schemaVersion' => 2,
            'dataSource' => 'allocations',
            'query' => [
                'scope' => ['group' => 'public', 'detail' => null],
                'period' => ['type' => 'last_12_months', 'year' => null, 'quarter' => null, 'month' => null],
                'metric' => 'allocation_count',
                'rows' => ['dimension' => 'time', 'grain' => 'month'],
            ],
            'presentation' => ['mode' => 'chart', 'chartType' => 'bar'],
            'title' => 'Allocations over time',
        ], null);

        self::assertSame([AnalysisMetricKey::AllocationCount], $config->metricKeys);
        self::assertSame(AnalysisMetricKey::AllocationCount, $config->visualMetricKey);
    }

    /**
     * #1017: stored period identifiers round-trip; a state without period falls back to the
     * rolling 12-month default.
     */
    public function testStoredPeriodIdentifiersMapToTheMatchingFilterPeriod(): void
    {
        self::bootKernel();
        $mapper = self::getContainer()->get(ExplorerConfigMapper::class);

        $state = static fn (?string $type): array => [
            'schemaVersion' => 2,
            'dataSource' => 'allocations',
            'query' => array_filter([
                'scope' => ['group' => 'public', 'detail' => null],
                'period' => null === $type ? null : ['type' => $type, 'year' => null, 'quarter' => null, 'month' => null],
                'metrics' => ['allocation_count'],
                'visualMetric' => 'allocation_count',
                'rows' => ['dimension' => 'time', 'grain' => 'month'],
            ], static fn (mixed $value): bool => null !== $value),
            'presentation' => ['chartType' => 'bar'],
            'title' => 'Allocations over time',
        ];

        self::assertSame(StatisticsFilterPeriod::Last12Months, $mapper->viewConfigFromState($state('last_12_months'), null)->statisticsFilter->period);
        self::assertSame(StatisticsFilterPeriod::AllTime, $mapper->viewConfigFromState($state('all'), null)->statisticsFilter->period);
        self::assertSame(StatisticsFilterPeriod::Last12Months, $mapper->viewConfigFromState($state(null), null)->statisticsFilter->period);

        $roundTrip = $mapper->toStateArray($mapper->viewConfigFromState($state('all'), null));
        self::assertSame('all', $roundTrip['query']['period']['type']);
    }

    public function testLegacyFlatStateIsUpgraded(): void
    {
        self::bootKernel();
        $mapper = self::getContainer()->get(ExplorerConfigMapper::class);

        $config = $mapper->viewConfigFromState([
            'scopeGroup' => 'public',
            'period' => 'last_12_months',
            'dimensionGrain' => 'year',
            'chartType' => 'line',
            'title' => 'Allocations over time',
        ], null);

        self::assertSame(AnalysisDimensionKey::Time->value, $config->rowAxis->dimensionKey);
        self::assertSame(AnalysisDimensionGrain::Year, $config->rowAxis->resolvedGrain());
        self::assertSame(ChartPresentationType::Line, $config->presentation->chartType);
    }

    public function testV2GenderMonthUpgradesToTimeRowsAndGenderColumns(): void
    {
        self::bootKernel();
        $mapper = self::getContainer()->get(ExplorerConfigMapper::class);

        $config = $mapper->viewConfigFromState([
            'schemaVersion' => 2,
            'dataSource' => 'allocations',
            'query' => [
                'scope' => ['group' => 'public', 'detail' => null],
                'period' => ['type' => 'last_12_months', 'year' => null, 'quarter' => null, 'month' => null],
                'metrics' => ['allocation_count'],
                'visualMetric' => 'allocation_count',
                'dimension' => 'gender',
                'grain' => 'month',
            ],
            'presentation' => ['mode' => 'chart', 'chartType' => 'grouped_bar'],
            'title' => 'Gender over time',
        ], null);

        self::assertSame(AnalysisDimensionKey::Time->value, $config->rowAxis->dimensionKey);
        self::assertSame(AnalysisDimensionGrain::Month, $config->rowAxis->resolvedGrain());
        self::assertSame(AnalysisDimensionKey::Gender->value, $config->columnAxis?->dimensionKey);
    }

    public function testChartRowLimitRoundTripAndDefault(): void
    {
        self::bootKernel();
        $mapper = self::getContainer()->get(ExplorerConfigMapper::class);
        $viewFactory = self::getContainer()->get(DefaultAnalysisViewFactory::class);

        $config = $viewFactory->createDefault(new StatisticsFilter(
            scope: StatisticsFilterScope::Public,
            hospitalId: null,
            cohortType: null,
            period: StatisticsFilterPeriod::Last12Months,
        ))
            ->withPresentation(new \App\Statistics\AnalysisExplorer\Domain\PresentationConfig(
                chartType: ChartPresentationType::Bar,
                chartRowLimit: ExplorerChartRowLimit::Top10,
            ));

        $state = $mapper->toStateArray($config);
        self::assertSame('10', $state['presentation']['chartRowLimit']);

        $restored = $mapper->viewConfigFromState($state, null);
        self::assertSame(ExplorerChartRowLimit::Top10, $restored->presentation->chartRowLimit);

        $legacyState = $mapper->viewConfigFromState([
            'schemaVersion' => 3,
            'dataSource' => 'allocations',
            'query' => [
                'scope' => ['group' => 'public', 'detail' => null],
                'period' => ['type' => 'last_12_months', 'year' => null, 'quarter' => null, 'month' => null],
                'metrics' => ['allocation_count'],
                'visualMetric' => 'allocation_count',
                'rows' => ['dimension' => 'time', 'grain' => 'month'],
            ],
            'presentation' => ['mode' => 'chart', 'chartType' => 'bar'],
            'title' => 'Allocations over time',
        ], null);

        self::assertSame(ExplorerChartRowLimit::All, $legacyState->presentation->chartRowLimit);
    }

    public function testBuildViewConfigFromLegacyDistributionMetricResolvesBoxPlot(): void
    {
        self::bootKernel();
        $mapper = self::getContainer()->get(ExplorerConfigMapper::class);

        $filterState = [
            'scope' => ['group' => 'public', 'detail' => null],
            'period' => ['type' => 'last_12_months', 'year' => null, 'quarter' => null, 'month' => null],
        ];

        $config = $mapper->buildViewConfig($filterState, [
            'dataSource' => AnalysisDataSourceKey::Hospitals->value,
            'dimension' => 'hospital_tier',
            'metric' => AnalysisMetricKey::BedsDistribution->value,
            'chartType' => ChartPresentationType::BoxPlot->value,
            'title' => 'Beds distribution by tier',
        ], null);

        self::assertSame([AnalysisMetricKey::BedsDistribution], $config->metricKeys);
        self::assertSame(AnalysisMetricKey::BedsDistribution, $config->visualMetricKey);
        self::assertSame(ChartPresentationType::BoxPlot, $config->presentation->chartType);
    }

    public function testBuildViewConfigUsesDataSourceDefaultWhenNoMetric(): void
    {
        self::bootKernel();
        $mapper = self::getContainer()->get(ExplorerConfigMapper::class);

        $filterState = [
            'scope' => ['group' => 'public', 'detail' => null],
            'period' => ['type' => 'last_12_months', 'year' => null, 'quarter' => null, 'month' => null],
        ];

        $config = $mapper->buildViewConfig($filterState, [
            'dataSource' => AnalysisDataSourceKey::Hospitals->value,
            'dimension' => 'hospital_tier',
            'title' => 'Hospitals by tier',
        ], null);

        self::assertSame([AnalysisMetricKey::HospitalCount], $config->metricKeys);
        self::assertSame(AnalysisMetricKey::HospitalCount, $config->visualMetricKey);
    }

    public function testMergeChartRowLimitIntoState(): void
    {
        self::bootKernel();
        $mapper = self::getContainer()->get(ExplorerConfigMapper::class);
        $viewFactory = self::getContainer()->get(DefaultAnalysisViewFactory::class);
        $state = $mapper->toStateArray($viewFactory->createDefault(new StatisticsFilter(
            scope: StatisticsFilterScope::Public,
            hospitalId: null,
            cohortType: null,
            period: StatisticsFilterPeriod::Last12Months,
        )));

        $merged = $mapper->mergeChartRowLimitIntoState($state, ExplorerChartRowLimit::Top5);
        self::assertSame('5', $merged['presentation']['chartRowLimit']);
    }

    public function testMonthPeriodClampsStoredYearGrainToDayIncludingColumns(): void
    {
        self::bootKernel();
        $mapper = self::getContainer()->get(ExplorerConfigMapper::class);

        $config = $mapper->viewConfigFromState([
            'schemaVersion' => 4,
            'dataSource' => 'allocations',
            'query' => [
                'scope' => ['group' => 'public', 'detail' => null],
                'period' => ['type' => 'month', 'year' => 2026, 'quarter' => null, 'month' => 4],
                'metrics' => ['allocation_count'],
                'visualMetric' => 'allocation_count',
                'rows' => ['dimension' => 'time', 'grain' => 'year'],
                'columns' => ['dimension' => 'gender', 'grain' => 'total'],
            ],
            'presentation' => ['mode' => 'chart', 'chartType' => 'grouped_bar'],
            'title' => 'Daily allocations by gender',
        ], null);

        self::assertSame(AnalysisDimensionGrain::Day, $config->rowAxis->resolvedGrain());
        self::assertSame(AnalysisDimensionKey::Gender->value, $config->columnAxis?->dimensionKey);
        self::assertSame(StatisticsFilterPeriod::Month, $config->statisticsFilter->period);
    }

    public function testSerializationOmitsPresentationMode(): void
    {
        self::bootKernel();
        $mapper = self::getContainer()->get(ExplorerConfigMapper::class);
        $state = $mapper->toStateArray(self::getContainer()->get(DefaultAnalysisViewFactory::class)->createDefault(new StatisticsFilter(
            scope: StatisticsFilterScope::Public,
            hospitalId: null,
            cohortType: null,
            period: StatisticsFilterPeriod::Last12Months,
        )));

        self::assertArrayNotHasKey('mode', $state['presentation']);
    }

    public function testUnknownCatalogKeysFail(): void
    {
        self::bootKernel();
        $mapper = self::getContainer()->get(ExplorerConfigMapper::class);

        $state = [
            'schemaVersion' => 4,
            'dataSource' => 'allocations',
            'query' => [
                'scope' => ['group' => 'public', 'detail' => null],
                'period' => ['type' => 'last_12_months', 'year' => null, 'quarter' => null, 'month' => null],
                'metrics' => ['allocation_count'],
                'visualMetric' => 'allocation_count',
                'rows' => ['dimension' => 'not_a_dimension', 'grain' => 'total'],
            ],
            'presentation' => ['chartType' => 'bar'],
            'title' => 'Broken',
        ];

        try {
            $mapper->viewConfigFromState($state, null);
            self::fail('Unknown dimension must fail.');
        } catch (InvalidExplorerConfigException) {
        }

        $state['query']['rows']['dimension'] = 'time';
        $state['query']['metrics'] = ['not_a_metric'];
        $state['query']['visualMetric'] = 'not_a_metric';

        try {
            $mapper->viewConfigFromState($state, null);
            self::fail('Unknown metric must fail.');
        } catch (InvalidExplorerConfigException) {
        }

        // Version 5 (#1346) is the current one; a newer version is refused.
        $state['schemaVersion'] = 6;
        $state['query']['metrics'] = ['allocation_count'];
        $state['query']['visualMetric'] = 'allocation_count';

        $this->expectException(InvalidExplorerConfigException::class);
        $mapper->viewConfigFromState($state, null);
    }

    public function testOmittedSchemaAndDataSourceStayReadable(): void
    {
        self::bootKernel();
        $mapper = self::getContainer()->get(ExplorerConfigMapper::class);
        $state = $mapper->toStateArray(self::getContainer()->get(DefaultAnalysisViewFactory::class)->createDefault(new StatisticsFilter(
            scope: StatisticsFilterScope::Public,
            hospitalId: null,
            cohortType: null,
            period: StatisticsFilterPeriod::Last12Months,
        )));
        unset($state['schemaVersion']);
        $state['dataSource'] = '';

        $restored = $mapper->viewConfigFromState($state, null);

        self::assertSame(AnalysisDataSourceKey::Allocations, $restored->dataSourceKey);
    }

    public function testUnknownPresentationPopulationAndHospitalFiltersFail(): void
    {
        self::bootKernel();
        $mapper = self::getContainer()->get(ExplorerConfigMapper::class);
        $state = $mapper->toStateArray(self::getContainer()->get(DefaultAnalysisViewFactory::class)->createDefault(new StatisticsFilter(
            scope: StatisticsFilterScope::Public,
            hospitalId: null,
            cohortType: null,
            period: StatisticsFilterPeriod::Last12Months,
        )));

        $invalidStates = [];
        $chart = $state;
        $chart['presentation']['chartType'] = 'not_a_chart';
        $invalidStates[] = $chart;

        $layout = $state;
        $layout['presentation']['tableLayout'] = 'not_a_layout';
        $invalidStates[] = $layout;

        $population = $state;
        $population['query']['hospitalPopulation'] = 'not_a_population';
        $invalidStates[] = $population;

        $source = $state;
        $source['dataSource'] = 'not_a_source';
        $invalidStates[] = $source;

        $grain = $state;
        $grain['query']['rows']['grain'] = 'not_a_grain';
        $invalidStates[] = $grain;

        $hospitals = $state;
        $hospitals['dataSource'] = 'hospitals';
        $hospitals['query']['filters'] = [['dimensionKey' => 'urgency', 'operator' => 'equals', 'value' => 1]];
        $invalidStates[] = $hospitals;

        $visual = $state;
        $visual['query']['visualMetric'] = 'percent_of_total';
        $invalidStates[] = $visual;

        $failures = 0;
        foreach ($invalidStates as $invalid) {
            try {
                $mapper->viewConfigFromState($invalid, null);
            } catch (InvalidExplorerConfigException) {
                ++$failures;
            }
        }

        self::assertSame(\count($invalidStates), $failures);
    }
}
