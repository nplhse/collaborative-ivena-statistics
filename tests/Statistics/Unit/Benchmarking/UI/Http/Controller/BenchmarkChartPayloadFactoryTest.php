<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\Benchmarking\UI\Http\Controller;

use App\Statistics\Benchmarking\Application\DTO\BenchmarkDistribution;
use App\Statistics\Benchmarking\Application\DTO\BenchmarkDistributionBucket;
use App\Statistics\Benchmarking\Application\DTO\BenchmarkHeader;
use App\Statistics\Benchmarking\Application\DTO\BenchmarkMetricKey;
use App\Statistics\Benchmarking\Application\DTO\BenchmarkReport;
use App\Statistics\Benchmarking\UI\Http\Controller\BenchmarkChartPayloadFactory;
use App\Tests\Statistics\Support\ComparisonChartPayloadFixtures;
use PHPUnit\Framework\TestCase;

final class BenchmarkChartPayloadFactoryTest extends TestCase
{
    public function testBuildsAgeGroupTransportTimeAndHeatmapPayloads(): void
    {
        $empty = new BenchmarkDistribution(BenchmarkMetricKey::Total, []);
        $report = new BenchmarkReport(
            // The chart payload does not read the header.
            new \ReflectionClass(BenchmarkHeader::class)->newInstanceWithoutConstructor(),
            [],
            [],
            $empty,
            ComparisonChartPayloadFixtures::heatmap('DayTime'),
            ComparisonChartPayloadFixtures::heatmap('Shift'),
            $empty,
            ComparisonChartPayloadFixtures::distribution(BenchmarkMetricKey::AgeGroups),
            new BenchmarkDistribution(BenchmarkMetricKey::TransportTimes, [
                new BenchmarkDistributionBucket('10_20', '10–20 min', 4, 6, 40.04, 60.06, 0.67),
            ]),
            $empty,
            $empty,
            $empty,
            $empty,
            $empty,
            $empty,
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
        ], new BenchmarkChartPayloadFactory(ComparisonChartPayloadFixtures::translator())->create($report));
    }
}
