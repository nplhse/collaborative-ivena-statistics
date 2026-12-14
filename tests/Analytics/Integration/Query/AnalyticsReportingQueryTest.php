<?php

declare(strict_types=1);

namespace App\Tests\Analytics\Integration\Query;

use App\Analytics\Application\Service\AnalyticsDailyAggregationService;
use App\Analytics\Domain\Entity\AnalyticsRequest;
use App\Analytics\Domain\Enum\BrowserFamily;
use App\Analytics\Domain\Enum\DeviceType;
use App\Analytics\Domain\Enum\FeatureArea;
use App\Analytics\Infrastructure\Query\AnalyticsReportingQuery;
use App\Analytics\Infrastructure\Repository\AnalyticsRequestRepository;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * Hybrid counts since a start date: aggregated past days come from the daily aggregates, all other days from the raw
 * rows, and an aggregated day whose raw rows still exist is counted once. Today is 19.11.2026 (Berlin), the window
 * starts on 17.11.2026, and 17.11. is aggregated.
 *
 * | Day                 | Route (feature area)                     | Signed in |
 * |---------------------|------------------------------------------|-----------|
 * | 16.11. 23:59:59     | app_stats_dashboard (dashboard)          | yes       | before the window
 * | 17.11. (aggregated) | app_stats_dashboard (dashboard)          | yes       |
 * | 17.11. (aggregated) | app_stats_analysis_explorer (analysis)   | yes       |
 * | 17.11. (aggregated) | app_explore_allocation (explore)         | no        |
 * | 18.11.              | app_stats_dashboard (dashboard)          | yes       |
 * | 18.11.              | app_stats_analysis_explorer (analysis)   | no        |
 * | 19.11. (today)      | app_stats_dashboard (dashboard)          | yes       |
 *
 * In the window: 6 requests; dashboard 3, analysis 2, explore 1; 4 signed in, 2 anonymous.
 */
final class AnalyticsReportingQueryTest extends DatabaseKernelTestCase
{
    use ClockSensitiveTrait;

    private AnalyticsReportingQuery $query;

    private \DateTimeImmutable $from;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        self::mockTime('2026-11-19 10:00:00');
        $this->query = self::getContainer()->get(AnalyticsReportingQuery::class);
        $this->from = new \DateTimeImmutable('2026-11-17 00:00:00', new \DateTimeZone('Europe/Berlin'));

        $this->saveRequest('2026-11-16 23:59:59', 'app_stats_dashboard', FeatureArea::Dashboard, true);
        $this->saveRequest('2026-11-17 10:00:00', 'app_stats_dashboard', FeatureArea::Dashboard, true);
        $this->saveRequest('2026-11-17 10:30:00', 'app_stats_analysis_explorer', FeatureArea::Analysis, true);
        $this->saveRequest('2026-11-17 10:40:00', 'app_explore_allocation', FeatureArea::Explore, false);
        $this->saveRequest('2026-11-18 11:00:00', 'app_stats_dashboard', FeatureArea::Dashboard, true);
        $this->saveRequest('2026-11-18 11:15:00', 'app_stats_analysis_explorer', FeatureArea::Analysis, false);
        $this->saveRequest('2026-11-19 08:00:00', 'app_stats_dashboard', FeatureArea::Dashboard, true);
        self::getContainer()->get(AnalyticsDailyAggregationService::class)->aggregateForDate(new \DateTimeImmutable('2026-11-17'));
    }

    public function testCountSinceCountsAnAggregatedDayOnce(): void
    {
        $count = $this->query->countSince($this->from);

        self::assertSame(6, $count);
    }

    public function testFeatureAreaDistributionSinceListsCountsAndSharesLargestFirst(): void
    {
        $areas = $this->query->featureAreaDistributionSince($this->from);

        // 3/6 = 50.0 %, 2/6 = 33.3 %, 1/6 = 16.7 % (one decimal place).
        self::assertSame([
            ['featureArea' => 'dashboard', 'requestCount' => 3, 'sharePercent' => 50.0],
            ['featureArea' => 'analysis', 'requestCount' => 2, 'sharePercent' => 33.3],
            ['featureArea' => 'explore', 'requestCount' => 1, 'sharePercent' => 16.7],
        ], $areas);
    }

    public function testTopRoutesSinceListsTheMostRequestedRoutesUpToTheLimit(): void
    {
        $routes = $this->query->topRoutesSince($this->from, 2);

        self::assertSame([
            ['routeName' => 'app_stats_dashboard', 'requestCount' => 3],
            ['routeName' => 'app_stats_analysis_explorer', 'requestCount' => 2],
        ], $routes);
    }

    public function testAuthenticationSplitSinceSeparatesSignedInAndAnonymousRequests(): void
    {
        $split = $this->query->authenticationSplitSince($this->from);

        self::assertSame(['authenticated' => 4, 'anonymous' => 2], $split);
    }

    private function saveRequest(string $berlinTime, string $routeName, FeatureArea $featureArea, bool $isAuthenticated): void
    {
        self::getContainer()->get(AnalyticsRequestRepository::class)->save(new AnalyticsRequest(
            occurredAt: new \DateTimeImmutable($berlinTime, new \DateTimeZone('Europe/Berlin')),
            routeName: $routeName,
            featureArea: $featureArea,
            httpStatus: 200,
            isAuthenticated: $isAuthenticated,
            userRole: $isAuthenticated ? 'ROLE_PARTICIPANT' : null,
            analyticsUserKey: $isAuthenticated ? 'user-r' : null,
            visitorKey: 'visitor-r',
            sessionKey: 'session-r',
            browserFamily: BrowserFamily::Firefox,
            deviceType: DeviceType::Desktop,
        ));
    }
}
