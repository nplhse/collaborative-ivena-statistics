<?php

declare(strict_types=1);

namespace App\Tests\Analytics\Integration\Service;

use App\Analytics\Application\Service\AnalyticsScheduledAggregationService;
use App\Analytics\Domain\Entity\AnalyticsRequest;
use App\Analytics\Domain\Enum\BrowserFamily;
use App\Analytics\Domain\Enum\DeviceType;
use App\Analytics\Domain\Enum\FeatureArea;
use App\Analytics\Infrastructure\Repository\AnalyticsRequestRepository;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use Doctrine\DBAL\Connection;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * The nightly run aggregates yesterday, catches up older completed days without an aggregation and purges expired
 * raw rows. Today is 19.11.2026 (Berlin), the retention cutoff is 20.10.2026.
 */
final class AnalyticsScheduledAggregationServiceTest extends DatabaseKernelTestCase
{
    use ClockSensitiveTrait;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        self::mockTime('2026-11-19 10:00:00');
    }

    public function testAggregatesYesterdayAndMissedDaysAndPurgesExpiredRawRows(): void
    {
        $this->saveRequest('2026-10-10 08:00:00'); // missed, before the cutoff: aggregated, then purged
        $this->saveRequest('2026-11-18 08:00:00'); // yesterday
        $this->saveRequest('2026-11-19 08:00:00'); // today is not complete yet

        $result = self::getContainer()->get(AnalyticsScheduledAggregationService::class)->run();

        self::assertSame(['2026-10-10', '2026-11-18'], $result->dates);
        self::assertSame(2, $result->daysProcessed);
        self::assertSame(2, $result->totalRawRequests);
        // Per day: 1 route row + 1 uniques row + 1 run marker (unclassified requests get no access rows).
        self::assertSame(6, $result->totalAggregateRows);
        self::assertSame(1, $result->rawRowsDeleted);
        self::assertSame(
            ['2026-11-18', '2026-11-19'],
            self::getContainer()->get(Connection::class)->fetchFirstColumn('SELECT CAST(occurred_at AS date)::text FROM analytics_request ORDER BY 1'),
        );
    }

    /**
     * The night after the 31st (#2695): July is counted before retention deletes 01.07. (cutoff 02.07.).
     */
    public function testCountsTheEndedMonthBeforeItsFirstDayIsPurged(): void
    {
        self::mockTime('2026-08-01 03:00:00');
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement(
            "INSERT INTO analytics_aggregation_run (date, raw_request_count, aggregate_rows_written, aggregated_at)
             SELECT d, 1, 1, '2026-07-31 02:15:00' FROM generate_series(DATE '2026-07-01', DATE '2026-07-30', INTERVAL '1 day') d",
        );
        $this->saveRequest('2026-07-01 08:00:00', 'user-a');
        $this->saveRequest('2026-07-31 08:00:00', 'user-b');

        $result = self::getContainer()->get(AnalyticsScheduledAggregationService::class)->run();

        self::assertSame(['2026-07'], $result->monthsCounted);
        self::assertSame(2, (int) $connection->fetchOne("SELECT users FROM analytics_active_users_monthly WHERE month = '2026-07-01'"));
        self::assertSame(1, $result->rawRowsDeleted, '01.07. is deleted after the count');
    }

    public function testAggregatesYesterdayAlsoWithoutRequests(): void
    {
        $result = self::getContainer()->get(AnalyticsScheduledAggregationService::class)->run();

        self::assertSame(['2026-11-18'], $result->dates);
        self::assertSame([1, 0, 1, 0], [$result->daysProcessed, $result->totalRawRequests, $result->totalAggregateRows, $result->rawRowsDeleted]);
    }

    private function saveRequest(string $berlinTime, string $userKey = 'user-s'): void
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
