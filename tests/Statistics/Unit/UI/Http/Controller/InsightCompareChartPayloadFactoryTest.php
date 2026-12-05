<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\UI\Http\Controller;

use App\Statistics\Application\InsightCompare\DTO\InsightCompareHeader;
use App\Statistics\Application\InsightCompare\DTO\InsightCompareReport;
use App\Statistics\Benchmarking\Application\DTO\BenchmarkDistribution;
use App\Statistics\Benchmarking\Application\DTO\BenchmarkDistributionBucket;
use App\Statistics\Benchmarking\Application\DTO\BenchmarkMetricKey;
use App\Statistics\UI\Http\Controller\InsightCompareChartPayloadFactory;
use App\Tests\Statistics\Support\ComparisonChartPayloadFixtures;
use PHPUnit\Framework\TestCase;

final class InsightCompareChartPayloadFactoryTest extends TestCase
{
    public function testBuildsAgeGroupTransportTimeAndHeatmapPayloads(): void
    {
        $empty = new BenchmarkDistribution(BenchmarkMetricKey::Total, []);
        $report = new InsightCompareReport(
            // The chart payload does not read the header.
            new \ReflectionClass(InsightCompareHeader::class)->newInstanceWithoutConstructor(),
            [],
            $empty,
            $empty,
            $empty,
            $empty,
            $empty,
            ComparisonChartPayloadFixtures::distribution(BenchmarkMetricKey::AgeGroups),
            new BenchmarkDistribution(BenchmarkMetricKey::TransportTimes, [
                new BenchmarkDistributionBucket('10_20', '10–20 min', 4, 6, 40.04, 60.06, 0.67),
            ]),
            ComparisonChartPayloadFixtures::heatmap('DayTime'),
            ComparisonChartPayloadFixtures::heatmap('Shift'),
            [],
            false,
            false,
        );

        self::assertSame([
            'ageGroups' => ComparisonChartPayloadFixtures::expectedDistributionPayload(),
            'transportTimes' => [
                'labels' => ['10–20 min'],
                'primary' => [40.0],
                'comparison' => [60.1],
                'primarySuppressed' => [null],
                'comparisonSuppressed' => [null],
            ],
            'heatmapDayTime' => ComparisonChartPayloadFixtures::expectedHeatmapPayload('DayTime'),
            'heatmapShift' => ComparisonChartPayloadFixtures::expectedHeatmapPayload('Shift'),
        ], new InsightCompareChartPayloadFactory(ComparisonChartPayloadFixtures::translator())->create($report));
    }
}
