<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\ClosureAnalytics\UI\Http\Controller;

use App\Shared\Application\Locale\ShareFormatter;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\DTO\StatisticsFilterPeriod;
use App\Statistics\Application\DTO\StatisticsFilterScope;
use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\Statistics\Application\TimeSeries\TimeSeriesGrain;
use App\Statistics\ClosureAnalytics\Application\ClosureDurationLabel;
use App\Statistics\ClosureAnalytics\Application\ClosureMonthCoverage;
use App\Statistics\ClosureAnalytics\Application\DTO\ClosureAnalyticsCriteria;
use App\Statistics\ClosureAnalytics\Application\DTO\ClosureDevelopmentSeries;
use App\Statistics\ClosureAnalytics\Application\DTO\ClosureHeatmapCell;
use App\Statistics\ClosureAnalytics\Application\DTO\ClosureTimeBucket;
use App\Statistics\ClosureAnalytics\UI\Http\Controller\ClosureAnalyticsChartPayloadFactory;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\Translator;

final class ClosureAnalyticsChartPayloadFactoryTest extends TestCase
{
    public function testDevelopmentChartUsesWholeHoursAndKeepsGaps(): void
    {
        $payload = $this->factory()->dashboard($this->development([
            new ClosureTimeBucket('2026-09', 0, 29, 29, 0, 1),
            new ClosureTimeBucket('2026-11', 0, 90, 90, 0, 1),
        ]), []);

        self::assertSame(['2026-09', '2026-10', '2026-11'], $payload['timeSeries']['labels']);
        self::assertSame([0, null, 2], $payload['timeSeries']['closedHours']);
    }

    /**
     * #2996: null means "may not be shown" in a heatmap. A time slot without a closure is an observed 0.
     */
    public function testHeatmapSlotWithoutClosureIsZero(): void
    {
        $payload = $this->factory()->dashboard($this->development([]), [new ClosureHeatmapCell(1, 1, 0, 30)]);

        self::assertSame([0, 0.5, 0], \array_slice($payload['heatmap']['matrix'][0], 0, 3));
    }

    /**
     * Imports for September and November, "now" is in December.
     *
     * @param list<ClosureTimeBucket> $buckets
     */
    private function development(array $buckets): ClosureDevelopmentSeries
    {
        return ClosureDevelopmentSeries::create(
            $buckets,
            new ClosureAnalyticsCriteria(
                new StatisticsScopeCriteria([1]),
                new StatisticsPeriodBounds(null),
                TimeSeriesGrain::Month,
                new StatisticsFilter(StatisticsFilterScope::MyHospitals, null, null, StatisticsFilterPeriod::AllTime),
            ),
            new ClosureMonthCoverage([1 => ['2026-09', '2026-11']]),
            new \DateTimeImmutable('2026-12-15 10:00:00'),
        );
    }

    private function factory(): ClosureAnalyticsChartPayloadFactory
    {
        $translator = new Translator('en');

        return new ClosureAnalyticsChartPayloadFactory($translator, new ShareFormatter($translator), new ClosureDurationLabel($translator));
    }
}
