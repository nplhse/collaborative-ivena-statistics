<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\Application\Overview;

use App\Statistics\Application\Contract\ProjectionEarliestDateProviderInterface;
use App\Statistics\Application\DTO\StatisticsContext;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\DTO\StatisticsFilterPeriod;
use App\Statistics\Application\DTO\StatisticsFilterScope;
use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Application\Overview\OverviewComparisonKind;
use App\Statistics\Application\Overview\OverviewComparisonPeriod;
use App\Statistics\Application\Overview\OverviewExecutiveKpiFactory;
use App\Statistics\Application\Overview\OverviewPeriodComparisonService;
use App\Statistics\Benchmarking\Application\BenchmarkMetricBuilder;
use App\Statistics\Benchmarking\Application\DTO\BenchmarkDistribution;
use App\Statistics\Benchmarking\Application\DTO\BenchmarkHeader;
use App\Statistics\Benchmarking\Application\DTO\BenchmarkHeatmapData;
use App\Statistics\Benchmarking\Application\DTO\BenchmarkMetric;
use App\Statistics\Benchmarking\Application\DTO\BenchmarkMetricFormat;
use App\Statistics\Benchmarking\Application\DTO\BenchmarkMetricKey;
use App\Statistics\Benchmarking\Application\DTO\BenchmarkReport;
use PHPUnit\Framework\TestCase;

final class OverviewExecutiveKpiFactoryTest extends TestCase
{
    /**
     * #1858: 30 cases in 30 days are 1.0 per day; when the total of the previous period is hidden, its cases per day
     * would give it away and are hidden as well.
     */
    public function testCasesPerDayFollowTheHiddenTotal(): void
    {
        $factory = new OverviewExecutiveKpiFactory(
            new BenchmarkMetricBuilder(),
            new OverviewPeriodComparisonService($this->createStub(ProjectionEarliestDateProviderInterface::class)),
        );
        $total = new BenchmarkMetric(BenchmarkMetricKey::Total, 30.0, 0.0, 0.0, null, null, BenchmarkMetricFormat::Count, 30, 30, 0, 0, null, '< 10');

        $metrics = $factory->build(
            new StatisticsContext(null, new StatisticsFilter(StatisticsFilterScope::Public, null, null, StatisticsFilterPeriod::Month)),
            $this->report($total),
            new OverviewComparisonPeriod(
                new StatisticsPeriodBounds(new \DateTimeImmutable('2026-03-01'), new \DateTimeImmutable('2026-03-31')),
                new StatisticsPeriodBounds(new \DateTimeImmutable('2026-01-30'), new \DateTimeImmutable('2026-03-01')),
                OverviewComparisonKind::Month,
            ),
        );

        $casesPerDay = $metrics[0];
        self::assertSame(
            [BenchmarkMetricKey::CasesPerDay, 1.0, null, '< 10', null],
            [$casesPerDay->key, $casesPerDay->primaryValue, $casesPerDay->primarySuppressionLabel, $casesPerDay->comparisonSuppressionLabel, $casesPerDay->ratio],
        );
    }

    private function report(BenchmarkMetric $total): BenchmarkReport
    {
        $empty = static fn (BenchmarkMetricKey $key): BenchmarkDistribution => new BenchmarkDistribution($key, []);

        return new BenchmarkReport(
            new BenchmarkHeader('A', 'B', '2026', '2026', 30, 0),
            [],
            [$total],
            $empty(BenchmarkMetricKey::IndicationMix),
            BenchmarkHeatmapData::empty(),
            BenchmarkHeatmapData::empty(),
            $empty(BenchmarkMetricKey::Gender),
            $empty(BenchmarkMetricKey::AgeGroups),
            $empty(BenchmarkMetricKey::TransportTimes),
            $empty(BenchmarkMetricKey::TransportType),
            $empty(BenchmarkMetricKey::DayTimeBuckets),
            $empty(BenchmarkMetricKey::ShiftBuckets),
            $empty(BenchmarkMetricKey::Urgency),
            $empty(BenchmarkMetricKey::ResourceProfile),
            $empty(BenchmarkMetricKey::ClinicalFeatures),
            false,
            false,
        );
    }
}
