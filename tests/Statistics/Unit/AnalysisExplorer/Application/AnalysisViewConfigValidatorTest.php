<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\AnalysisExplorer\Application;

use App\Statistics\AnalysisExplorer\Application\AnalysisViewConfigValidator;
use App\Statistics\AnalysisExplorer\Domain\AnalysisViewConfig;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisAxisRef;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDataSourceKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDimensionGrain;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDimensionKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisMetricKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\ChartPresentationType;
use App\Statistics\AnalysisExplorer\Domain\Exception\InvalidExplorerConfigException;
use App\Statistics\AnalysisExplorer\Domain\PresentationConfig;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\DTO\StatisticsFilterPeriod;
use App\Statistics\Application\DTO\StatisticsFilterScope;
use App\Statistics\GenericAnalysis\Domain\DTO\AnalysisFilter;
use App\Statistics\GenericAnalysis\Domain\Enum\AnalysisFilterOperator;
use App\Tests\Statistics\Support\AnalysisExplorerTestSupport;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use PHPUnit\Framework\TestCase;

final class AnalysisViewConfigValidatorTest extends TestCase
{
    use AnalysisExplorerTestSupport;

    #[DoesNotPerformAssertions]
    public function testValidAllocationsConfigPasses(): void
    {
        $validator = new AnalysisViewConfigValidator(
            $this->createDataSourceCapabilitiesRegistry(),
            $this->createExplorerMetricCapabilityPolicy(),
            $this->createSecurityWithoutUser(),
        );
        $validator->validate(new AnalysisViewConfig(
            dataSourceKey: AnalysisDataSourceKey::Allocations,
            metricKeys: [AnalysisMetricKey::AllocationCount],
            visualMetricKey: AnalysisMetricKey::AllocationCount,
            rowAxis: AnalysisAxisRef::time(AnalysisDimensionGrain::Year),
            columnAxis: null,
            statisticsFilter: new StatisticsFilter(
                scope: StatisticsFilterScope::Public,
                hospitalId: null,
                cohortType: null,
                period: StatisticsFilterPeriod::AllTime,
            ),
            presentation: new PresentationConfig(chartType: ChartPresentationType::Line),
            title: 'Allocations over time',
        ));
    }

    #[DoesNotPerformAssertions]
    public function testTimeRowsWithGenderColumnsAndGroupedBarPasses(): void
    {
        $validator = new AnalysisViewConfigValidator(
            $this->createDataSourceCapabilitiesRegistry(),
            $this->createExplorerMetricCapabilityPolicy(),
            $this->createSecurityWithoutUser(),
        );
        $validator->validate(new AnalysisViewConfig(
            dataSourceKey: AnalysisDataSourceKey::Allocations,
            metricKeys: [AnalysisMetricKey::AllocationCount],
            visualMetricKey: AnalysisMetricKey::AllocationCount,
            rowAxis: AnalysisAxisRef::time(AnalysisDimensionGrain::Month),
            columnAxis: AnalysisAxisRef::breakdown(AnalysisDimensionKey::Gender->value),
            statisticsFilter: new StatisticsFilter(
                scope: StatisticsFilterScope::Public,
                hospitalId: null,
                cohortType: null,
                period: StatisticsFilterPeriod::AllTime,
            ),
            presentation: new PresentationConfig(chartType: ChartPresentationType::GroupedBar),
            title: 'Allocations by gender over time',
        ));
    }

    public function testTimeRowsWithGenderColumnsRejectsBarChartType(): void
    {
        $validator = new AnalysisViewConfigValidator(
            $this->createDataSourceCapabilitiesRegistry(),
            $this->createExplorerMetricCapabilityPolicy(),
            $this->createSecurityWithoutUser(),
        );

        try {
            $validator->validate(new AnalysisViewConfig(
                dataSourceKey: AnalysisDataSourceKey::Allocations,
                metricKeys: [AnalysisMetricKey::AllocationCount],
                visualMetricKey: AnalysisMetricKey::AllocationCount,
                rowAxis: AnalysisAxisRef::time(AnalysisDimensionGrain::Month),
                columnAxis: AnalysisAxisRef::breakdown(AnalysisDimensionKey::Gender->value),
                statisticsFilter: new StatisticsFilter(
                    scope: StatisticsFilterScope::Public,
                    hospitalId: null,
                    cohortType: null,
                    period: StatisticsFilterPeriod::AllTime,
                ),
                presentation: new PresentationConfig(chartType: ChartPresentationType::Bar),
                title: 'Allocations by gender over time',
            ));
            self::fail('Expected InvalidExplorerConfigException');
        } catch (InvalidExplorerConfigException $exception) {
            self::assertSame('stats.analysis_explorer.validation.unsupported_chart', $exception->translationKey);
            self::assertSame('bar', $exception->parameters['chart']);
        }
    }

    public function testTimeRowsWithTotalGrainIsSupported(): void
    {
        $validator = new AnalysisViewConfigValidator(
            $this->createDataSourceCapabilitiesRegistry(),
            $this->createExplorerMetricCapabilityPolicy(),
            $this->createSecurityWithoutUser(),
        );

        $config = new AnalysisViewConfig(
            dataSourceKey: AnalysisDataSourceKey::Allocations,
            metricKeys: [AnalysisMetricKey::AllocationCount],
            visualMetricKey: AnalysisMetricKey::AllocationCount,
            rowAxis: AnalysisAxisRef::time(AnalysisDimensionGrain::Total),
            columnAxis: null,
            statisticsFilter: new StatisticsFilter(
                scope: StatisticsFilterScope::Public,
                hospitalId: null,
                cohortType: null,
                period: StatisticsFilterPeriod::AllTime,
            ),
            presentation: new PresentationConfig(chartType: ChartPresentationType::Bar),
            title: 'Allocations over time',
        );

        $validator->validate($config);

        self::assertSame(AnalysisDimensionGrain::Total, $config->rowAxis->resolvedGrain());
    }

    public function testRateAndDistributionMetricsRejectConfig(): void
    {
        $validator = new AnalysisViewConfigValidator(
            $this->createDataSourceCapabilitiesRegistry(),
            $this->createExplorerMetricCapabilityPolicy(),
            $this->createSecurityWithoutUser(),
        );

        try {
            $validator->validate(new AnalysisViewConfig(
                dataSourceKey: AnalysisDataSourceKey::Allocations,
                metricKeys: [
                    AnalysisMetricKey::AllocationCount,
                    AnalysisMetricKey::ResusRate,
                    AnalysisMetricKey::PercentOfTotal,
                ],
                visualMetricKey: AnalysisMetricKey::ResusRate,
                rowAxis: AnalysisAxisRef::breakdown(AnalysisDimensionKey::Gender->value),
                columnAxis: null,
                statisticsFilter: new StatisticsFilter(
                    scope: StatisticsFilterScope::Public,
                    hospitalId: null,
                    cohortType: null,
                    period: StatisticsFilterPeriod::AllTime,
                ),
                presentation: new PresentationConfig(chartType: ChartPresentationType::Line),
                title: 'Rates and distribution',
            ));
            self::fail('Expected InvalidExplorerConfigException');
        } catch (InvalidExplorerConfigException $exception) {
            self::assertSame('stats.analysis_explorer.validation.incompatible_metrics', $exception->translationKey);
        }
    }

    public function testHospitalAnalysisRejectsFilters(): void
    {
        $validator = new AnalysisViewConfigValidator(
            $this->createDataSourceCapabilitiesRegistry(),
            $this->createExplorerMetricCapabilityPolicy(),
            $this->createSecurityWithoutUser(),
        );

        try {
            $validator->validate(new AnalysisViewConfig(
                dataSourceKey: AnalysisDataSourceKey::Hospitals,
                metricKeys: [AnalysisMetricKey::HospitalCount],
                visualMetricKey: AnalysisMetricKey::HospitalCount,
                rowAxis: AnalysisAxisRef::breakdown(AnalysisDimensionKey::HospitalTier->value),
                columnAxis: null,
                statisticsFilter: new StatisticsFilter(
                    scope: StatisticsFilterScope::Public,
                    hospitalId: null,
                    cohortType: null,
                    period: StatisticsFilterPeriod::AllTime,
                ),
                presentation: new PresentationConfig(chartType: ChartPresentationType::Bar),
                title: 'Hospitals by tier',
                filters: [
                    new AnalysisFilter('hospital_tier', AnalysisFilterOperator::Equals, 'basic'),
                ],
            ));
            self::fail('Expected InvalidExplorerConfigException');
        } catch (InvalidExplorerConfigException $exception) {
            self::assertSame('stats.analysis_explorer.validation.invalid', $exception->translationKey);
        }
    }
}
