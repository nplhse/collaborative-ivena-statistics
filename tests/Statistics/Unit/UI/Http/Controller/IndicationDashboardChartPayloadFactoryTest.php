<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\UI\Http\Controller;

use App\Statistics\Application\IndicationDashboard\DTO\IndicationChartSeries;
use App\Statistics\Application\IndicationDashboard\DTO\IndicationDashboardHeader;
use App\Statistics\Application\IndicationDashboard\DTO\IndicationDashboardResult;
use App\Statistics\Application\IndicationDashboard\DTO\IndicationHeatmapData;
use App\Statistics\Application\IndicationDashboard\DTO\IndicationSummaryDeck;
use App\Statistics\Infrastructure\Query\IndicationDashboard\Dto\IndicationDashboardMetricsRow;
use App\Statistics\UI\Http\Controller\IndicationDashboardChartPayloadFactory;
use PHPUnit\Framework\TestCase;

final class IndicationDashboardChartPayloadFactoryTest extends TestCase
{
    public function testBuildsTimeSeriesAndBothHeatmapPayloads(): void
    {
        $result = new IndicationDashboardResult(
            new IndicationDashboardHeader(12, 'STEMI', 1234, 9),
            new IndicationSummaryDeck(9, [], []),
            [],
            new IndicationChartSeries(['2026-01', '2026-02'], [7, null], [null, '< 3']),
            new IndicationHeatmapData(['Mon', 'Sun'], ['Night', 'Day'], [[4, null], [0, 5]], 5, suppressedLabels: [[null, '< 3'], [null, null]]),
            new IndicationHeatmapData(['Mon'], ['Night shift'], [[9]], 9),
            [],
            [],
            [],
            [],
            [],
            null,
            // The chart payload does not read the metrics row.
            new \ReflectionClass(IndicationDashboardMetricsRow::class)->newInstanceWithoutConstructor(),
        );

        self::assertSame([
            'timeSeries' => [
                'labels' => ['2026-01', '2026-02'],
                'values' => [7, null],
                'suppressedLabels' => [null, '< 3'],
                'levels' => [],
            ],
            'heatmapDayTime' => [
                'rowLabels' => ['Mon', 'Sun'],
                'columnLabels' => ['Night', 'Day'],
                'matrix' => [[4, null], [0, 5]],
                'max' => 5,
                'suppressedLabels' => [[null, '< 3'], [null, null]],
            ],
            'heatmapShift' => [
                'rowLabels' => ['Mon'],
                'columnLabels' => ['Night shift'],
                'matrix' => [[9]],
                'max' => 9,
                'suppressedLabels' => [],
            ],
        ], new IndicationDashboardChartPayloadFactory()->create($result));
    }
}
