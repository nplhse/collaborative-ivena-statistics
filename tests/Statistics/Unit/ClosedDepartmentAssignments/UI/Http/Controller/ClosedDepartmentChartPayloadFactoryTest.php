<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\ClosedDepartmentAssignments\UI\Http\Controller;

use App\Statistics\ClosedDepartmentAssignments\Application\DTO\ClosedDepartmentDistributionRow;
use App\Statistics\ClosedDepartmentAssignments\Application\DTO\ClosedDepartmentHeatmapData;
use App\Statistics\ClosedDepartmentAssignments\Application\DTO\ClosedDepartmentTimeSeries;
use App\Statistics\ClosedDepartmentAssignments\Application\DTO\ClosedDepartmentTransportStats;
use App\Statistics\ClosedDepartmentAssignments\UI\Http\Controller\ClosedDepartmentChartPayloadFactory;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\Loader\ArrayLoader;
use Symfony\Component\Translation\Translator;

final class ClosedDepartmentChartPayloadFactoryTest extends TestCase
{
    public function testSummaryPassesTimeSeriesAndHeatmapThrough(): void
    {
        $payload = $this->factory()->createSummary(
            new ClosedDepartmentTimeSeries(['2026-01', '2026-02'], [4, null], [40.0, null], [null, '< 3']),
            new ClosedDepartmentHeatmapData(['Mon'], ['00–02', '02–04'], [[2, null]], 2, [[null, '< 3']]),
        );

        self::assertSame([
            'timeSeries' => [
                'labels' => ['2026-01', '2026-02'],
                'counts' => [4, null],
                'shares' => [40.0, null],
                'suppressedLabels' => [null, '< 3'],
                'levels' => [],
            ],
            'heatmap' => [
                'rowLabels' => ['Mon'],
                'columnLabels' => ['00–02', '02–04'],
                'matrix' => [[2, null]],
                'suppressedLabels' => [[null, '< 3']],
            ],
        ], $payload);
    }

    /**
     * Labels come from the closed buckets; an empty bucket is drawn as 0, a hidden one carries null and its text
     * (#2966). The regular buckets are not part of the chart.
     */
    public function testTransportComparesClosedAndTotalShares(): void
    {
        $payload = $this->factory()->createTransport(new ClosedDepartmentTransportStats(
            24.0,
            18.0,
            6.0,
            [
                new ClosedDepartmentDistributionRow('statistics.distribution.transport_time_bucket.10_20', 1, null),
                new ClosedDepartmentDistributionRow('statistics.distribution.transport_time_bucket.20_30', 3, null, suppressionLabel: '< 3'),
            ],
            [new ClosedDepartmentDistributionRow('statistics.distribution.transport_time_bucket.10_20', 6, 100.0)],
            [
                new ClosedDepartmentDistributionRow('statistics.distribution.transport_time_bucket.10_20', 7, 70.0),
                new ClosedDepartmentDistributionRow('statistics.distribution.transport_time_bucket.20_30', 3, 30.0),
            ],
        ));

        self::assertSame([
            'transport' => [
                'labels' => ['10–20 min', '20–30 min'],
                'closedShares' => [0.0, null],
                'totalShares' => [70.0, 30.0],
                'closedSuppressedLabels' => [null, '< 3'],
                'totalSuppressedLabels' => [null, null],
                'closedLabel' => 'Geschlossen',
                'totalLabel' => 'Gesamt',
            ],
        ], $payload);
    }

    private function factory(): ClosedDepartmentChartPayloadFactory
    {
        $translator = new Translator('de');
        $translator->addLoader('array', new ArrayLoader());
        $translator->addResource('array', [
            'statistics.distribution.transport_time_bucket.10_20' => '10–20 min',
            'statistics.distribution.transport_time_bucket.20_30' => '20–30 min',
            'stats.closed_department.compare.closed' => 'Geschlossen',
            'stats.closed_department.compare.total' => 'Gesamt',
        ], 'de', 'statistics');

        return new ClosedDepartmentChartPayloadFactory($translator);
    }
}
