<?php

declare(strict_types=1);

namespace App\Tests\Analytics\Integration\Service;

use App\Analytics\Application\Service\AnalyticsRawRetentionService;
use App\Analytics\Domain\Entity\AnalyticsAggregationRun;
use App\Analytics\Domain\Entity\AnalyticsRequest;
use App\Analytics\Domain\Enum\BrowserFamily;
use App\Analytics\Domain\Enum\DeviceType;
use App\Analytics\Domain\Enum\FeatureArea;
use App\Analytics\Infrastructure\Query\AnalyticsRetentionQuery;
use App\Analytics\Infrastructure\Repository\AnalyticsRequestRepository;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * Raw rows of aggregated days are deleted after the retention period. Today is 19.11.2026 (Berlin) and the test
 * environment keeps 30 days, so the cutoff is 20.10.2026: aggregated days before it are purged.
 */
final class AnalyticsRawRetentionServiceTest extends DatabaseKernelTestCase
{
    use ClockSensitiveTrait;

    private Connection $connection;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        self::mockTime('2026-11-19 10:00:00');
        $this->connection = self::getContainer()->get(Connection::class);
    }

    public function testDryRunListsExpiredAggregatedDaysWithoutDeleting(): void
    {
        $this->seedAroundTheCutoff();

        $result = self::getContainer()->get(AnalyticsRawRetentionService::class)->purgeExpiredRaw(true);

        self::assertSame(['2026-10-19'], $result->datesCleaned);
        self::assertSame(1, $result->requestsDeleted);
        self::assertSame(3, $this->requestsOn('2026-10-15', '2026-10-19', '2026-10-20'));
    }

    public function testPurgeDeletesRawRowsOfAggregatedDaysBeforeTheCutoffOnly(): void
    {
        $this->seedAroundTheCutoff();

        $result = self::getContainer()->get(AnalyticsRawRetentionService::class)->purgeExpiredRaw();

        self::assertSame(['2026-10-19'], $result->datesCleaned);
        self::assertSame(1, $result->requestsDeleted);
        self::assertSame(0, $this->requestsOn('2026-10-19'));
        self::assertSame(1, $this->requestsOn('2026-10-15'), 'not aggregated yet');
        self::assertSame(1, $this->requestsOn('2026-10-20'), 'the cutoff day itself');
    }

    public function testPurgeWithoutExpiredAggregatedDaysDeletesNothing(): void
    {
        $this->saveRequest('2026-10-15 09:00:00');

        $result = self::getContainer()->get(AnalyticsRawRetentionService::class)->purgeExpiredRaw();

        self::assertSame([[], 0], [$result->datesCleaned, $result->requestsDeleted]);
        self::assertSame(1, $this->requestsOn('2026-10-15'));
    }

    public function testRetentionIsAtLeastOneDay(): void
    {
        $service = new AnalyticsRawRetentionService($this->connection, new AnalyticsRetentionQuery($this->connection), 0);

        self::assertSame(1, $service->retentionDays());
    }

    public function testARetentionOfZeroDaysStillKeepsYesterday(): void
    {
        $this->saveRequest('2026-11-17 09:00:00');
        $this->saveRequest('2026-11-18 09:00:00');
        $this->markAggregated('2026-11-17', '2026-11-18');
        $service = new AnalyticsRawRetentionService($this->connection, new AnalyticsRetentionQuery($this->connection), 0);

        $result = $service->purgeExpiredRaw();

        self::assertSame(['2026-11-17'], $result->datesCleaned);
        self::assertSame(1, $this->requestsOn('2026-11-18'));
    }

    public function testPurgeMarksTheDeletedDays(): void
    {
        $this->seedAroundTheCutoff();

        self::getContainer()->get(AnalyticsRawRetentionService::class)->purgeExpiredRaw();

        $runs = self::getContainer()->get(EntityManagerInterface::class)->getRepository(AnalyticsAggregationRun::class)->findBy([], ['date' => 'ASC']);
        self::assertSame(
            ['2026-10-19' => '2026-11-19 10:00', '2026-10-20' => null],
            array_combine(
                array_map(static fn (AnalyticsAggregationRun $run): string => $run->getDate()->format('Y-m-d'), $runs),
                array_map(static fn (AnalyticsAggregationRun $run): ?string => $run->getRawPurgedAt()?->format('Y-m-d H:i'), $runs),
            ),
            'only the deleted day is marked, at the Berlin time of the purge',
        );
    }

    /**
     * October 2026 is aggregated from its first day and has no monthly count (#2695): its days are held for up to 7
     * days after the cutoff 20.10., so only the days before 13.10. are deleted.
     */
    public function testDaysOfAMonthNotCountedYetAreHeldForSevenDays(): void
    {
        $this->markAggregatedBetween('2026-10-01', '2026-10-31');

        $result = self::getContainer()->get(AnalyticsRawRetentionService::class)->purgeExpiredRaw();

        self::assertSame(['2026-10-01', '2026-10-12'], [$result->datesCleaned[0], $result->datesCleaned[11]]);
        self::assertCount(12, $result->datesCleaned, '01.10.–12.10.');
    }

    public function testDaysOfACountedMonthAreNotHeld(): void
    {
        $this->markAggregatedBetween('2026-10-01', '2026-10-31');
        $this->connection->insert('analytics_active_users_monthly', ['month' => '2026-10-01', 'users' => 3, 'counted_at' => '2026-11-01 02:15:00']);

        $result = self::getContainer()->get(AnalyticsRawRetentionService::class)->purgeExpiredRaw();

        self::assertCount(19, $result->datesCleaned, '01.10.–19.10.');
    }

    public function testDaysOfAMonthWithDeletedDaysAreNotHeld(): void
    {
        $this->markAggregatedBetween('2026-10-01', '2026-10-31');
        $this->connection->executeStatement("UPDATE analytics_aggregation_run SET raw_purged_at = '2026-11-01 02:15:00' WHERE date = '2026-10-02'");

        $result = self::getContainer()->get(AnalyticsRawRetentionService::class)->purgeExpiredRaw();

        self::assertCount(19, $result->datesCleaned, 'the month can no longer be counted');
    }

    private function markAggregatedBetween(string $first, string $last): void
    {
        $this->connection->executeStatement(
            "INSERT INTO analytics_aggregation_run (date, raw_request_count, aggregate_rows_written, aggregated_at)
             SELECT d, 1, 1, '2026-11-19 02:15:00' FROM generate_series(CAST(:first AS date), CAST(:last AS date), INTERVAL '1 day') d",
            ['first' => $first, 'last' => $last],
        );
    }

    /**
     * One request on each of 15.10. (not aggregated), 19.10. and 20.10. (both aggregated).
     */
    private function seedAroundTheCutoff(): void
    {
        $this->saveRequest('2026-10-15 09:00:00');
        $this->saveRequest('2026-10-19 23:30:00');
        $this->saveRequest('2026-10-20 00:30:00');
        $this->markAggregated('2026-10-19', '2026-10-20');
    }

    private function markAggregated(string ...$dates): void
    {
        foreach ($dates as $date) {
            $this->connection->insert('analytics_aggregation_run', [
                'date' => $date,
                'raw_request_count' => 1,
                'aggregate_rows_written' => 1,
                'aggregated_at' => '2026-11-19 02:15:00',
            ]);
        }
    }

    private function requestsOn(string ...$dates): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM analytics_request WHERE CAST(occurred_at AS date) IN (:dates)',
            ['dates' => $dates],
            ['dates' => ArrayParameterType::STRING],
        );
    }

    private function saveRequest(string $berlinTime): void
    {
        self::getContainer()->get(AnalyticsRequestRepository::class)->save(new AnalyticsRequest(
            occurredAt: new \DateTimeImmutable($berlinTime, new \DateTimeZone('Europe/Berlin')),
            routeName: 'app_stats_dashboard',
            featureArea: FeatureArea::Dashboard,
            httpStatus: 200,
            isAuthenticated: false,
            userRole: null,
            analyticsUserKey: null,
            visitorKey: null,
            sessionKey: null,
            browserFamily: BrowserFamily::Firefox,
            deviceType: DeviceType::Desktop,
        ));
    }
}
