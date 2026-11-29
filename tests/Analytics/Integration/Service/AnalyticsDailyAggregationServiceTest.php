<?php

declare(strict_types=1);

namespace App\Tests\Analytics\Integration\Service;

use App\Analytics\Application\Service\AnalyticsDailyAggregationService;
use App\Analytics\Domain\Entity\AnalyticsRequest;
use App\Analytics\Domain\Enum\BrowserFamily;
use App\Analytics\Domain\Enum\DeviceType;
use App\Analytics\Domain\Enum\FeatureArea;
use App\Analytics\Infrastructure\Repository\AnalyticsRequestRepository;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use Doctrine\DBAL\Connection;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * Rebuilding one day of daily aggregates. Today is 19.11.2026 (Berlin); counted accesses have their own test in
 * AnalyticsAccessDailyAggregationTest, rolling WAU/MAU in AnalyticsActiveUsersAggregationTest.
 */
final class AnalyticsDailyAggregationServiceTest extends DatabaseKernelTestCase
{
    use ClockSensitiveTrait;

    private AnalyticsDailyAggregationService $service;

    private Connection $connection;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        self::mockTime('2026-11-19 10:00:00');
        $this->service = self::getContainer()->get(AnalyticsDailyAggregationService::class);
        $this->connection = self::getContainer()->get(Connection::class);
    }

    public function testReAggregatingADayReplacesItsRowsInsteadOfAddingThem(): void
    {
        $this->saveRequest('2026-11-17 12:00:00', 'app_stats_dashboard', FeatureArea::Dashboard, 'user-a');
        $this->saveRequest('2026-11-17 13:00:00', 'app_stats_analysis_explorer', FeatureArea::Analysis, 'user-a');
        $this->service->aggregateForDate(new \DateTimeImmutable('2026-11-17'));

        $result = $this->service->aggregateForDate(new \DateTimeImmutable('2026-11-17'));

        // 2 route rows + 1 uniques row + 1 run marker; the requests are unclassified, so no access rows.
        self::assertSame([2, 4], [$result->rawRequestCount, $result->aggregateRowsWritten]);
        self::assertSame(1, $this->rowsOn('analytics_aggregation_run', '2026-11-17'));
        self::assertSame(2, $this->rowsOn('analytics_request_daily', '2026-11-17'));
        self::assertSame(1, (int) $this->connection->fetchOne("SELECT dau FROM analytics_uniques_daily WHERE date = '2026-11-17'"));
    }

    public function testADayWithoutRequestsGetsOnlyTheAggregationMarker(): void
    {
        $result = $this->service->aggregateForDate(new \DateTimeImmutable('2026-11-14'));

        self::assertFalse($result->keptExisting);
        self::assertSame([0, 1], [$result->rawRequestCount, $result->aggregateRowsWritten]);
        self::assertSame(0, (int) $this->connection->fetchOne("SELECT raw_request_count FROM analytics_aggregation_run WHERE date = '2026-11-14'"));
        self::assertSame(0, $this->rowsOn('analytics_request_daily', '2026-11-14'));
    }

    public function testReAggregatingAPurgedDayKeepsItsAggregates(): void
    {
        // Counted: 1 signed in, 1 anonymous; 1 anonymous request is not counted.
        $this->saveRequest('2026-10-10 09:00:00', 'app_stats_dashboard', FeatureArea::Dashboard, 'user-p', true);
        $this->saveRequest('2026-10-10 09:05:00', 'app_stats_dashboard', FeatureArea::Dashboard, null, true);
        $this->saveRequest('2026-10-10 09:10:00', 'app_default', FeatureArea::Home, null, false);
        $this->service->aggregateForDate(new \DateTimeImmutable('2026-10-10'));
        $this->connection->executeStatement('DELETE FROM analytics_request');

        $result = $this->service->aggregateForDate(new \DateTimeImmutable('2026-10-10'));

        self::assertTrue($result->keptExisting);
        self::assertSame([0, 0], [$result->rawRequestCount, $result->aggregateRowsWritten]);
        self::assertSame(3, (int) $this->connection->fetchOne("SELECT SUM(request_count) FROM analytics_request_daily WHERE date = '2026-10-10'"));
        self::assertSame(3, (int) $this->connection->fetchOne("SELECT raw_request_count FROM analytics_aggregation_run WHERE date = '2026-10-10'"));
        self::assertSame(
            [0 => 1, 1 => 1],
            $this->connection->fetchAllKeyValue("SELECT is_authenticated::int, access_count FROM analytics_access_daily WHERE date = '2026-10-10' ORDER BY 1"),
        );
    }

    private function rowsOn(string $table, string $date): int
    {
        return (int) $this->connection->fetchOne(sprintf('SELECT COUNT(*) FROM %s WHERE date = :date', $table), ['date' => $date]);
    }

    private function saveRequest(string $berlinTime, string $routeName, FeatureArea $featureArea, ?string $userKey, ?bool $countedAccess = null): void
    {
        self::getContainer()->get(AnalyticsRequestRepository::class)->save(new AnalyticsRequest(
            occurredAt: new \DateTimeImmutable($berlinTime, new \DateTimeZone('Europe/Berlin')),
            routeName: $routeName,
            featureArea: $featureArea,
            httpStatus: 200,
            isAuthenticated: null !== $userKey,
            userRole: null !== $userKey ? 'ROLE_PARTICIPANT' : null,
            analyticsUserKey: $userKey,
            visitorKey: 'visitor-agg',
            sessionKey: 'session-agg',
            browserFamily: BrowserFamily::Firefox,
            deviceType: DeviceType::Desktop,
            countedAccess: $countedAccess,
        ));
    }
}
