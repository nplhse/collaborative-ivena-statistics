<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\AnalysisExplorer\Application;

use App\Statistics\AnalysisExplorer\Application\AnalysisAxisResolver;
use App\Statistics\AnalysisExplorer\Domain\DataSourceCapabilities;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisAxisRef;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDataSourceKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDimensionGrain;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDimensionKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisMetricKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\ChartPresentationType;
use App\Statistics\AnalysisExplorer\Domain\Enum\ExplorerDimensionCategory;
use App\Statistics\AnalysisExplorer\Domain\Exception\InvalidExplorerConfigException;
use App\Statistics\Application\DTO\StatisticsFilterPeriod;
use App\Tests\Statistics\Support\AnalysisExplorerTestSupport;
use PHPUnit\Framework\TestCase;

final class AnalysisAxisResolverTest extends TestCase
{
    use AnalysisExplorerTestSupport;

    public function testClampsMonthGrainToDayWhenPeriodIsMonth(): void
    {
        $capabilities = $this->createAllocationsCapabilitiesProvider()->capabilities();
        $resolver = new AnalysisAxisResolver();

        $resolved = $resolver->resolve(
            AnalysisAxisRef::time(AnalysisDimensionGrain::Month),
            $capabilities,
            StatisticsFilterPeriod::Month,
        );

        self::assertSame(AnalysisDimensionGrain::Day, $resolved->resolvedGrain());
    }

    public function testClampsYearGrainToMonthWhenPeriodIsYear(): void
    {
        $capabilities = $this->createAllocationsCapabilitiesProvider()->capabilities();
        $resolver = new AnalysisAxisResolver();

        $resolved = $resolver->resolve(
            AnalysisAxisRef::time(AnalysisDimensionGrain::Year),
            $capabilities,
            StatisticsFilterPeriod::Year,
        );

        self::assertSame(AnalysisDimensionGrain::CalendarMonth, $resolved->resolvedGrain());
    }

    public function testClampsQuarterGrainToMonthWhenPeriodIsQuarter(): void
    {
        $capabilities = $this->createAllocationsCapabilitiesProvider()->capabilities();
        $resolver = new AnalysisAxisResolver();

        $resolved = $resolver->resolve(
            AnalysisAxisRef::time(AnalysisDimensionGrain::Quarter),
            $capabilities,
            StatisticsFilterPeriod::Quarter,
        );

        self::assertSame(AnalysisDimensionGrain::Month, $resolved->resolvedGrain());
    }

    public function testKeepsWeekGrainWithinAYearPeriod(): void
    {
        $capabilities = $this->createAllocationsCapabilitiesProvider()->capabilities();
        $resolver = new AnalysisAxisResolver();

        $resolved = $resolver->resolve(
            AnalysisAxisRef::time(AnalysisDimensionGrain::Week),
            $capabilities,
            StatisticsFilterPeriod::Year,
        );

        self::assertSame(AnalysisDimensionGrain::Week, $resolved->resolvedGrain());
    }

    public function testDoesNotClampYearGrainForAllTime(): void
    {
        $capabilities = $this->createAllocationsCapabilitiesProvider()->capabilities();
        $resolver = new AnalysisAxisResolver();

        $resolved = $resolver->resolve(
            AnalysisAxisRef::time(AnalysisDimensionGrain::Year),
            $capabilities,
            StatisticsFilterPeriod::AllTime,
        );

        self::assertSame(AnalysisDimensionGrain::Year, $resolved->resolvedGrain());
    }

    public function testForcesBreakdownAxesToTotal(): void
    {
        $capabilities = $this->createAllocationsCapabilitiesProvider()->capabilities();
        $resolver = new AnalysisAxisResolver();

        $resolved = $resolver->resolve(
            new AnalysisAxisRef(AnalysisDimensionKey::Gender->value, AnalysisDimensionGrain::Month),
            $capabilities,
            StatisticsFilterPeriod::Month,
        );

        self::assertSame(AnalysisDimensionGrain::Total, $resolved->resolvedGrain());
    }

    public function testKeepsTotalGrainOnTimeAxis(): void
    {
        $capabilities = $this->createAllocationsCapabilitiesProvider()->capabilities();
        $resolver = new AnalysisAxisResolver();

        $resolved = $resolver->resolve(
            AnalysisAxisRef::time(AnalysisDimensionGrain::Total),
            $capabilities,
            StatisticsFilterPeriod::AllTime,
        );

        self::assertSame(AnalysisDimensionGrain::Total, $resolved->resolvedGrain());
        self::assertSame('allocation_total', $resolved->toRegistryKey());
    }

    public function testKeepsRequestedGrainWhenPeriodIsOmitted(): void
    {
        $capabilities = $this->createAllocationsCapabilitiesProvider()->capabilities();
        $resolver = new AnalysisAxisResolver();

        $resolved = $resolver->resolveFromStrings(
            AnalysisDimensionKey::Time->value,
            AnalysisDimensionGrain::Year->value,
            $capabilities,
        );

        self::assertSame(AnalysisDimensionGrain::Year, $resolved->resolvedGrain());
    }

    public function testKeepsRequestedGrainWhenClampedGrainIsUnsupported(): void
    {
        $capabilities = new DataSourceCapabilities(
            dataSourceKey: AnalysisDataSourceKey::Allocations,
            dimensions: [AnalysisDimensionKey::Time->value],
            primaryMetrics: [AnalysisMetricKey::AllocationCount],
            metrics: [AnalysisMetricKey::AllocationCount],
            timeGrains: [
                AnalysisDimensionGrain::Month,
                AnalysisDimensionGrain::Year,
                AnalysisDimensionGrain::Quarter,
                AnalysisDimensionGrain::Week,
            ],
            chartTypes: [ChartPresentationType::Bar],
            defaultDimension: AnalysisDimensionKey::Time->value,
            defaultMetric: AnalysisMetricKey::AllocationCount,
            defaultTimeGrain: AnalysisDimensionGrain::Month,
            defaultChartType: ChartPresentationType::Bar,
            dimensionCategories: [AnalysisDimensionKey::Time->value => ExplorerDimensionCategory::TimeAndCalendar],
        );
        $resolver = new AnalysisAxisResolver();

        $resolved = $resolver->resolve(
            AnalysisAxisRef::time(AnalysisDimensionGrain::Month),
            $capabilities,
            StatisticsFilterPeriod::Month,
        );

        self::assertSame(AnalysisDimensionGrain::Month, $resolved->resolvedGrain());
    }

    public function testResolveFromStringsFallsBackToTimeAndRejectsUnknownValues(): void
    {
        $capabilities = $this->createAllocationsCapabilitiesProvider()->capabilities();
        $resolver = new AnalysisAxisResolver();

        $resolved = $resolver->resolveFromStrings('', null, $capabilities);

        self::assertSame(AnalysisDimensionKey::Time->value, $resolved->dimensionKey);
        self::assertSame(AnalysisDimensionGrain::CalendarMonth, $resolved->resolvedGrain());

        try {
            $resolver->resolveFromStrings('not_a_dimension', 'month', $capabilities);
            self::fail('Unknown dimensions must fail.');
        } catch (InvalidExplorerConfigException) {
        }

        $this->expectException(InvalidExplorerConfigException::class);
        $resolver->resolveFromStrings('time', 'not_a_grain', $capabilities);
    }
}
