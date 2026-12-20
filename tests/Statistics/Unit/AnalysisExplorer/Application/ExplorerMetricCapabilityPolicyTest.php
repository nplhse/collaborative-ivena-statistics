<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\AnalysisExplorer\Application;

use App\Statistics\AnalysisExplorer\Application\ExplorerMetricCapabilityPolicy;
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
use App\Tests\Statistics\Support\AnalysisExplorerTestSupport;
use PHPUnit\Framework\TestCase;

final class ExplorerMetricCapabilityPolicyTest extends TestCase
{
    use AnalysisExplorerTestSupport;

    private ExplorerMetricCapabilityPolicy $policy;

    protected function setUp(): void
    {
        $this->policy = $this->createExplorerMetricCapabilityPolicy();
    }

    public function testCanShowPercentOfTotalForGenderBreakdown(): void
    {
        $config = $this->config(
            rowAxis: AnalysisAxisRef::breakdown(AnalysisDimensionKey::Gender->value),
            columnAxis: null,
        );

        self::assertTrue($this->policy->canShowPercentOfTotal($config));
    }

    public function testCanShowPercentOfTotalWithColumnAxis(): void
    {
        $config = $this->config(
            rowAxis: AnalysisAxisRef::time(AnalysisDimensionGrain::Month),
            columnAxis: AnalysisAxisRef::breakdown(AnalysisDimensionKey::Gender->value),
        );

        self::assertTrue($this->policy->canShowPercentOfTotal($config));
    }

    public function testCanShowPercentOfTotalForTemporalRows(): void
    {
        $config = $this->config(
            rowAxis: AnalysisAxisRef::time(AnalysisDimensionGrain::Month),
            columnAxis: null,
        );

        self::assertTrue($this->policy->canShowPercentOfTotal($config));
    }

    public function testNormalizeMetricKeysDropsPercentWhenRatePresent(): void
    {
        $config = $this->config(
            rowAxis: AnalysisAxisRef::time(AnalysisDimensionGrain::Month),
            columnAxis: null,
        );

        $normalized = $this->policy->normalizeMetricKeys([
            AnalysisMetricKey::AllocationCount,
            AnalysisMetricKey::ResusRate,
            AnalysisMetricKey::PercentOfTotal,
        ], $config);

        self::assertSame(
            [AnalysisMetricKey::AllocationCount, AnalysisMetricKey::ResusRate],
            $normalized,
        );
    }

    public function testNormalizeMetricKeysEnsuresAllocationCountWithPercent(): void
    {
        $config = $this->config(
            rowAxis: AnalysisAxisRef::breakdown(AnalysisDimensionKey::Gender->value),
            columnAxis: null,
        );

        $normalized = $this->policy->normalizeMetricKeys([
            AnalysisMetricKey::PercentOfTotal,
        ], $config);

        self::assertSame(
            [AnalysisMetricKey::AllocationCount, AnalysisMetricKey::PercentOfTotal],
            $normalized,
        );
    }

    public function testHospitalAllocationDerivedMetricsAreAllowedForTierBreakdown(): void
    {
        $config = $this->hospitalConfig(
            rowAxis: AnalysisAxisRef::breakdown(AnalysisDimensionKey::HospitalTier->value),
            metricKeys: [AnalysisMetricKey::TotalAllocations, AnalysisMetricKey::AvgAllocationsPerHospital],
            visualMetricKey: AnalysisMetricKey::TotalAllocations,
        );

        $available = $this->policy->metricsForConfig($config);

        self::assertContains(AnalysisMetricKey::TotalAllocations, $available);
        self::assertContains(AnalysisMetricKey::AvgAllocationsPerHospital, $available);
        self::assertContains(AnalysisMetricKey::SumBeds, $available);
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
            title: 'Test',
        );
    }

    /**
     * @param list<AnalysisMetricKey> $metricKeys
     */
    private function hospitalConfig(
        AnalysisAxisRef $rowAxis,
        array $metricKeys,
        AnalysisMetricKey $visualMetricKey,
    ): AnalysisViewConfig {
        return new AnalysisViewConfig(
            dataSourceKey: AnalysisDataSourceKey::Hospitals,
            metricKeys: $metricKeys,
            visualMetricKey: $visualMetricKey,
            rowAxis: $rowAxis,
            columnAxis: null,
            statisticsFilter: new StatisticsFilter(
                scope: StatisticsFilterScope::Public,
                hospitalId: null,
                cohortType: null,
                period: StatisticsFilterPeriod::Last12Months,
            ),
            presentation: new PresentationConfig(chartType: ChartPresentationType::Bar),
            title: 'Hospitals test',
        );
    }
}
