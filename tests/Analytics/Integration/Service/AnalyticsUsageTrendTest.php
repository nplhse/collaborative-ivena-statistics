<?php

declare(strict_types=1);

namespace App\Tests\Analytics\Integration\Service;

use App\Analytics\Application\Service\AnalyticsDashboardService;
use App\Analytics\Domain\Entity\AnalyticsRequest;
use App\Analytics\Domain\Enum\BrowserFamily;
use App\Analytics\Domain\Enum\DeviceType;
use App\Analytics\Domain\Enum\FeatureArea;
use App\Analytics\Infrastructure\Repository\AnalyticsRequestRepository;
use App\Shared\Application\DateTime\CalendarBucket;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use Doctrine\DBAL\Connection;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * Usage trend and previous MAU on the admin dashboard (#1322). Today is 19.11.2026 (Berlin).
 */
final class AnalyticsUsageTrendTest extends DatabaseKernelTestCase
{
    use ClockSensitiveTrait;

    private Connection $connection;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = self::getContainer()->get(Connection::class);
        self::mockTime('2026-11-19 10:00:00');

        $this->aggregatedDay('2026-11-18', dau: 3, wau: 5, mau: 8);
        $this->aggregatedDay('2026-11-17', dau: null, wau: 4, mau: null); // no requests that day
        $this->aggregatedDay('2026-10-20', dau: 1, wau: null, mau: 6);    // 30 days before today

        $this->visit('user-x', '2026-11-19 08:00:00');
        $this->visit('user-y', '2026-11-19 09:00:00');
        $this->visit('user-z', '2026-11-15 09:00:00');
    }

    public function testTrendShowsAggregatedDaysAndTodayFromRawRows(): void
    {
        $trend = self::getContainer()->get(AnalyticsDashboardService::class)->getUsageTrend(90, CalendarBucket::Day);

        self::assertCount(90, $trend->labels);
        self::assertSame('22.08.', $trend->labels[0]);
        self::assertSame('19.11.', $trend->labels[89]);

        self::assertSame([null, 0, 3, 2], \array_slice($trend->dau, 86), '16.11. not aggregated, 17.11. without requests, today x and y');
        self::assertSame([null, 4, 5, 3], \array_slice($trend->wau, 86), 'today: x, y, z');
        self::assertSame([null, null, 8, 3], \array_slice($trend->mau, 86));
        self::assertSame(6, $trend->mau[59], '20.10.');
        self::assertTrue($trend->hasMonthlyHistory());
    }

    public function test90DaysShowTheAverageDailyUsersAndTheUsersOfEachEndedWeek(): void
    {
        // Weeks from Monday; 16.–19.11. is the current week, 9.–15.11. ended on Sunday 15.11.
        $this->aggregatedDay('2026-11-15', dau: 4, wau: 9, mau: null);
        $this->aggregatedDay('2026-11-12', dau: 2, wau: 3, mau: null);

        $trend = self::getContainer()->get(AnalyticsDashboardService::class)->getUsageTrend(90, CalendarBucket::Week);

        self::assertSame(['17.08.', '16.11.'], [$trend->labels[0], $trend->labels[13]]);
        self::assertSame([3.0, 9], [$trend->dau[12], $trend->wau[12]], '(2 + 4) / 2 counted days; WAU of Sunday 15.11.');
        self::assertSame([1.7, null], [$trend->dau[13], $trend->wau[13]], '(0 + 3 + 2) / 3 counted days of 16.–19.11.; the week has not ended');
        self::assertNull($trend->mau);
        self::assertSame(['labels', 'dau', 'wau'], array_keys($trend->toChartValue()));
    }

    public function testAllDataShowsTheAverageDailyUsersPerMonthSinceTheFirstAggregatedDay(): void
    {
        $this->connection->insert('analytics_active_users_monthly', ['month' => '2026-10-01', 'users' => 4, 'counted_at' => '2026-11-01 02:15:00']);

        $trend = self::getContainer()->get(AnalyticsDashboardService::class)->getUsageTrend(null, CalendarBucket::Month);

        self::assertSame(['10/2026', '11/2026'], $trend->labels, 'first aggregated day 20.10.');
        self::assertSame([1.0, 1.7], $trend->dau, 'October: 20.10. alone; November: (0 + 3 + 2) / 3');
        self::assertNull($trend->wau);
        self::assertSame([4, 3], $trend->mau, 'October stored; November to date from the raw rows: x, y, z (#2695)');
    }

    public function testPreviousMauIsTheStoredMauOfTheDay30DaysAgo(): void
    {
        $users = self::getContainer()->get(AnalyticsDashboardService::class)->getActiveUsers();

        self::assertSame(['dau' => 2, 'wau' => 3, 'mau' => 3, 'previousMau' => 6], $users);
    }

    public function testWithoutHistoryThereIsNoPreviousMauAndNoMonthlyLine(): void
    {
        $this->connection->executeStatement('DELETE FROM analytics_active_users_daily');
        $service = self::getContainer()->get(AnalyticsDashboardService::class);

        self::assertNull($service->getActiveUsers()['previousMau']);
        self::assertFalse($service->getUsageTrend(90, CalendarBucket::Day)->hasMonthlyHistory(), 'today alone does not count as history');
    }

    private function aggregatedDay(string $date, ?int $dau, ?int $wau, ?int $mau): void
    {
        $this->connection->insert('analytics_aggregation_run', [
            'date' => $date,
            'raw_request_count' => $dau ?? 0,
            'aggregate_rows_written' => 1,
            'aggregated_at' => '2026-11-19 02:15:00',
        ]);
        if (null !== $dau) {
            $this->connection->insert('analytics_uniques_daily', ['date' => $date, 'dau' => $dau, 'distinct_visitors' => $dau, 'distinct_sessions' => $dau]);
        }
        $this->connection->insert('analytics_active_users_daily', ['date' => $date, 'wau' => $wau, 'mau' => $mau]);
    }

    private function visit(string $userKey, string $berlinTime): void
    {
        self::getContainer()->get(AnalyticsRequestRepository::class)->save(new AnalyticsRequest(
            occurredAt: new \DateTimeImmutable($berlinTime, new \DateTimeZone('Europe/Berlin')),
            routeName: 'app_stats_dashboard',
            featureArea: FeatureArea::Dashboard,
            httpStatus: 200,
            isAuthenticated: true,
            userRole: 'ROLE_PARTICIPANT',
            analyticsUserKey: $userKey,
            visitorKey: 'visitor-'.$userKey,
            sessionKey: 'session-'.$userKey,
            browserFamily: BrowserFamily::Firefox,
            deviceType: DeviceType::Desktop,
        ));
    }
}
