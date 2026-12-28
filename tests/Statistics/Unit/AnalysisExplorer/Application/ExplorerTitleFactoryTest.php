<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\AnalysisExplorer\Application;

use App\Statistics\AnalysisExplorer\Application\ExplorerTitleFactory;
use App\Statistics\AnalysisExplorer\Domain\AnalysisViewConfig;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisAxisRef;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDataSourceKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDimensionGrain;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDimensionKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisMetricKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\ChartPresentationType;
use App\Statistics\AnalysisExplorer\Domain\PresentationConfig;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\DTO\StatisticsFilterPeriod;
use App\Statistics\Application\DTO\StatisticsFilterScope;
use App\Statistics\Application\FactSource\EncounterFactSourceRegistry;
use App\Statistics\Contract\FactSource\EncounterFactSource;
use App\Statistics\Contract\FactSource\EncounterFactSourceProviderInterface;
use App\Statistics\Contract\FactSource\FactMeasure;
use App\Tests\Statistics\Support\ExplorerDimensionLabelTestSupport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatorInterface;

final class ExplorerTitleFactoryTest extends TestCase
{
    use ExplorerDimensionLabelTestSupport;

    public function testTitleForGenderTotalUsesSummedTitle(): void
    {
        $factory = $this->titleFactory($this->translator([
            'stats.analysis_explorer.allocations_by_dimension' => 'Allocations by {dimension}',
            'stats.analysis_explorer.dimension.gender' => 'gender',
        ]));

        self::assertSame(
            'Allocations by gender',
            $factory->titleForAxes(AnalysisAxisRef::breakdown(AnalysisDimensionKey::Gender->value), null, AnalysisDataSourceKey::Allocations, AnalysisMetricKey::AllocationCount),
        );
    }

    public function testTitleForGenderMonthUsesOverTimeTitle(): void
    {
        $factory = $this->titleFactory($this->translator([
            'stats.analysis_explorer.allocations_by_dimension_over_time' => 'Allocations by {dimension} over time',
            'stats.analysis_explorer.dimension.gender' => 'gender',
        ]));

        self::assertSame(
            'Allocations by gender over time',
            $factory->titleForAxes(
                AnalysisAxisRef::time(AnalysisDimensionGrain::CalendarMonth),
                AnalysisAxisRef::breakdown(AnalysisDimensionKey::Gender->value),
                AnalysisDataSourceKey::Allocations,
                AnalysisMetricKey::AllocationCount,
            ),
        );
    }

    public function testTitleForAgeGroupByMonthUsesCrossTabTitle(): void
    {
        $factory = $this->titleFactory($this->translator([
            'stats.analysis_explorer.allocations_by_dimension_by_temporal' => '{dimension} by {temporal}',
            'stats.analysis_explorer.dimension.age_group' => 'age group',
            'stats.analysis_explorer.dimension.month' => 'month',
        ]));

        self::assertSame(
            'age group by month',
            $factory->titleForAxes(
                AnalysisAxisRef::breakdown(AnalysisDimensionKey::AgeGroup->value),
                AnalysisAxisRef::time(AnalysisDimensionGrain::Month),
                AnalysisDataSourceKey::Allocations,
                AnalysisMetricKey::AllocationCount,
            ),
        );
    }

    public function testTitleForConfigFollowsTheAnalysisShape(): void
    {
        $factory = $this->titleFactory($this->translator([
            'stats.analysis_explorer.allocations_over_time' => 'over time',
            'stats.analysis_explorer.allocations_by_dimension' => 'by {dimension}',
            'stats.analysis_explorer.allocations_cross_tab' => '{rows} x {columns}',
            'stats.analysis_explorer.dimension.gender' => 'gender',
            'stats.analysis_explorer.dimension.urgency' => 'urgency',
        ]));

        self::assertSame('over time', $factory->titleForConfig($this->config(
            AnalysisAxisRef::time(AnalysisDimensionGrain::CalendarMonth),
            null,
        )));
        self::assertSame('by gender', $factory->titleForConfig($this->config(
            AnalysisAxisRef::breakdown(AnalysisDimensionKey::Gender->value),
            null,
        )));
        self::assertSame('gender x urgency', $factory->titleForConfig($this->config(
            AnalysisAxisRef::breakdown(AnalysisDimensionKey::Gender->value),
            AnalysisAxisRef::breakdown(AnalysisDimensionKey::Urgency->value),
        )));
    }

    public function testHospitalCrossTabNamesHospitals(): void
    {
        $factory = $this->titleFactory($this->translator([
            'stats.analysis_explorer.hospitals_cross_tab' => 'Hospitals: {rows} × {columns}',
            'stats.analysis_explorer.dimension.hospital_location' => 'location',
            'stats.analysis_explorer.dimension.hospital_tier' => 'care tier',
        ]));

        self::assertSame(
            'Hospitals: location × care tier',
            $factory->titleForAxes(
                AnalysisAxisRef::breakdown(AnalysisDimensionKey::HospitalLocation->value),
                AnalysisAxisRef::breakdown(AnalysisDimensionKey::HospitalTier->value),
                AnalysisDataSourceKey::Hospitals,
                AnalysisMetricKey::HospitalCount,
            ),
        );
    }

    /**
     * @return iterable<string, array{string, AnalysisAxisRef, ?AnalysisAxisRef, AnalysisDataSourceKey, AnalysisMetricKey}>
     */
    public static function metricTitles(): iterable
    {
        $month = AnalysisAxisRef::time(AnalysisDimensionGrain::Month);
        $monthOfYear = AnalysisAxisRef::time(AnalysisDimensionGrain::CalendarMonth);
        $gender = AnalysisAxisRef::breakdown(AnalysisDimensionKey::Gender->value);
        $urgency = AnalysisAxisRef::breakdown(AnalysisDimensionKey::Urgency->value);
        $allocations = AnalysisDataSourceKey::Allocations;

        yield 'rate over time' => ['Resus rate over time', $monthOfYear, null, $allocations, AnalysisMetricKey::ResusRate];
        yield 'seasonal rate' => ['Resus rate within the year', $month, null, $allocations, AnalysisMetricKey::ResusRate];
        yield 'seasonal rate by dimension' => ['Resus rate by gender within the year', $month, $gender, $allocations, AnalysisMetricKey::ResusRate];
        yield 'rate by dimension' => ['Resus rate by gender', $gender, null, $allocations, AnalysisMetricKey::ResusRate];
        yield 'rate by dimension over time' => ['Resus rate by gender over time', $monthOfYear, $gender, $allocations, AnalysisMetricKey::ResusRate];
        yield 'rate by dimension by month' => ['Resus rate by gender by month', $gender, $month, $allocations, AnalysisMetricKey::ResusRate];
        yield 'rate cross tab' => ['Resus rate: gender x urgency', $gender, $urgency, $allocations, AnalysisMetricKey::ResusRate];
        yield 'beds of hospitals' => ['Average beds by gender', $gender, null, AnalysisDataSourceKey::Hospitals, AnalysisMetricKey::AvgBeds];
        yield 'share display is a view of the count' => ['Allocations by gender', $gender, null, $allocations, AnalysisMetricKey::PercentOfTotal];
    }

    #[DataProvider('metricTitles')]
    public function testTitleNamesTheMetric(string $expected, AnalysisAxisRef $rowAxis, ?AnalysisAxisRef $columnAxis, AnalysisDataSourceKey $dataSource, AnalysisMetricKey $metricKey): void
    {
        $factory = $this->titleFactory($this->translator([
            'stats.analysis_explorer.metric_over_time' => '{metric} over time',
            'stats.analysis_explorer.metric_over_the_year' => '{metric} within the year',
            'stats.analysis_explorer.metric_by_dimension_over_the_year' => '{metric} by {dimension} within the year',
            'stats.analysis_explorer.metric_by_dimension' => '{metric} by {dimension}',
            'stats.analysis_explorer.metric_by_dimension_over_time' => '{metric} by {dimension} over time',
            'stats.analysis_explorer.metric_by_dimension_by_temporal' => '{metric} by {dimension} by {temporal}',
            'stats.analysis_explorer.metric_cross_tab' => '{metric}: {rows} x {columns}',
            'stats.analysis_explorer.allocations_by_dimension' => 'Allocations by {dimension}',
            'stats.analysis_explorer.metric.resus_rate' => 'Resus rate',
            'stats.analysis_explorer.metric.avg_beds' => 'Average beds',
            'stats.analysis_explorer.dimension.gender' => 'gender',
            'stats.analysis_explorer.dimension.urgency' => 'urgency',
            'stats.analysis_explorer.dimension.month' => 'month',
        ]));

        self::assertSame($expected, $factory->titleForAxes($rowAxis, $columnAxis, $dataSource, $metricKey));
    }

    public function testTitleNamesThePluginMeasure(): void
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
                    dimensions: [],
                    measures: [new FactMeasure('stay.minutes', 'minutes', new TranslatableMessage('Minutes in hospital'))],
                    pluginRecord: true,
                )];
            }
        };
        $translator = $this->translator([
            'stats.analysis_explorer.metric_by_dimension' => '{metric} by {dimension}',
            'stats.analysis_explorer.metric_profile.measure_distribution_of' => 'Distribution of {measure}',
            'stats.analysis_explorer.dimension.gender' => 'gender',
        ]);
        $factory = new ExplorerTitleFactory(
            $this->explorerDimensionLabels($translator),
            $this->explorerMetricLabels($translator, $this->explorerPluginDimensions(new EncounterFactSourceRegistry([$provider]))),
            $translator,
        );

        self::assertSame('Distribution of Minutes in hospital by gender', $factory->titleForAxes(
            AnalysisAxisRef::breakdown(AnalysisDimensionKey::Gender->value),
            null,
            AnalysisDataSourceKey::Allocations,
            AnalysisMetricKey::MeasureDistribution,
            'stay.minutes',
        ));
    }

    private function config(AnalysisAxisRef $rowAxis, ?AnalysisAxisRef $columnAxis): AnalysisViewConfig
    {
        return new AnalysisViewConfig(
            dataSourceKey: AnalysisDataSourceKey::Allocations,
            metricKeys: [AnalysisMetricKey::AllocationCount],
            visualMetricKey: AnalysisMetricKey::AllocationCount,
            rowAxis: $rowAxis,
            columnAxis: $columnAxis,
            statisticsFilter: new StatisticsFilter(
                scope: StatisticsFilterScope::Public,
                hospitalId: null,
                cohortType: null,
                period: StatisticsFilterPeriod::Last12Months,
            ),
            presentation: new PresentationConfig(chartType: ChartPresentationType::Bar),
            title: 'Ignored',
        );
    }

    /**
     * @param array<string, string> $map
     */
    private function translator(array $map): TranslatorInterface
    {
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(
            static function (string $id, array $parameters = []) use ($map): string {
                $template = $map[$id] ?? $id;

                return strtr($template, array_combine(
                    array_map(static fn (string $key): string => '{'.$key.'}', array_keys($parameters)),
                    array_values($parameters),
                ));
            },
        );

        return $translator;
    }

    private function titleFactory(TranslatorInterface $translator): ExplorerTitleFactory
    {
        return new ExplorerTitleFactory($this->explorerDimensionLabels($translator), $this->explorerMetricLabels($translator), $translator);
    }
}
