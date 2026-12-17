<?php

declare(strict_types=1);

namespace App\Tests\Analytics\Integration\Service;

use App\Analytics\Application\Service\AnalyticsMonthlyUsersService;
use App\Analytics\Domain\Entity\AnalyticsActiveUsersMonthly;
use App\Analytics\Domain\Entity\AnalyticsRequest;
use App\Analytics\Domain\Enum\BrowserFamily;
use App\Analytics\Domain\Enum\DeviceType;
use App\Analytics\Domain\Enum\FeatureArea;
use App\Analytics\Infrastructure\Repository\AnalyticsRequestRepository;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * Distinct users per Berlin calendar month (#2695). Today is 03.03.2027; the ended months are November 2026 (30 days),
 * December 2026 and January 2027 (31 days) and February 2027 (28 days). Every day from 01.10.2026 to 02.03.2027 is
 * aggregated unless a test says otherwise.
 */
final class AnalyticsMonthlyUsersServiceTest extends DatabaseKernelTestCase
{
    use ClockSensitiveTrait;

    private Connection $connection;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        self::mockTime('2027-03-03 10:00:00');
        $this->connection = self::getContainer()->get(Connection::class);
    }

    public function testCountsEveryEndedMonthWithinItsBerlinCalendarBoundaries(): void
    {
        $this->markAggregatedBetween('2026-11-01', '2027-03-02');
        $this->visit('user-g', '2026-11-30 23:59:00'); // last minute of November
        $this->visit('user-h', '2026-12-01 00:00:00'); // first minute of December
        $this->visit('user-f', '2026-12-31 23:59:00'); // 31st of December
        $this->visit('user-e', '2027-01-01 00:00:00');
        $this->visit('user-d', '2027-01-31 23:59:00');
        $this->visit('user-a', '2027-02-01 00:30:00'); // 31.01. 23:30 UTC, but February in Berlin
        $this->visit('user-a', '2027-02-14 12:00:00'); // counted once
        $this->visit('user-b', '2027-02-28 23:30:00'); // last day of a 28-day month
        $this->visit('user-c', '2027-03-01 00:10:00'); // March is not ended

        $counted = $this->service()->countEndedMonths();

        self::assertSame(['2026-11', '2026-12', '2027-01', '2027-02'], $counted);
        self::assertSame(
            ['2026-11-01' => 1, '2026-12-01' => 2, '2027-01-01' => 2, '2027-02-01' => 2],
            $this->stored(),
            'November: g; December: h, f; January: e, d; February: a, b',
        );

        $february = self::getContainer()->get(EntityManagerInterface::class)->getRepository(AnalyticsActiveUsersMonthly::class)
            ->findOneBy(['month' => new \DateTimeImmutable('2027-02-01')]);
        self::assertNotNull($february?->getId());
        self::assertSame(['2027-02-01', 2, '2027-03-03 10:00'], [
            $february->getMonth()->format('Y-m-d'),
            $february->getUsers(),
            $february->getCountedAt()->format('Y-m-d H:i'),
        ]);
    }

    public function testAMonthWithDeletedRawRowsOrWithoutItsFirstDayIsNotCounted(): void
    {
        $this->markAggregatedBetween('2026-10-02', '2027-03-02'); // 01.10. was never aggregated
        $this->connection->executeStatement("UPDATE analytics_aggregation_run SET raw_purged_at = '2027-01-01 02:15:00' WHERE date = '2026-12-31'");

        $counted = $this->service()->countEndedMonths();

        self::assertSame(['2026-11', '2027-01', '2027-02'], $counted, 'October lacks its first day, December its last day');
    }

    public function testAStoredMonthIsNotCountedAgain(): void
    {
        $this->markAggregatedBetween('2027-02-01', '2027-03-02');
        $this->connection->insert('analytics_active_users_monthly', ['month' => '2027-02-01', 'users' => 9, 'counted_at' => '2027-03-01 02:15:00']);
        $this->visit('user-a', '2027-02-10 09:00:00');

        self::assertSame([], $this->service()->countEndedMonths());
        self::assertSame(['2027-02-01' => 9], $this->stored());
    }

    public function testTheCurrentMonthIsCountedUpToNow(): void
    {
        $this->visit('user-b', '2027-02-28 23:59:00');
        $this->visit('user-a', '2027-03-01 00:00:00');
        $this->visit('user-c', '2027-03-03 09:00:00');
        $this->visit('user-a', '2027-03-03 09:30:00');

        self::assertSame(2, $this->service()->currentMonthToDate());
    }

    private function service(): AnalyticsMonthlyUsersService
    {
        return self::getContainer()->get(AnalyticsMonthlyUsersService::class);
    }

    private function markAggregatedBetween(string $first, string $last): void
    {
        $this->connection->executeStatement(
            "INSERT INTO analytics_aggregation_run (date, raw_request_count, aggregate_rows_written, aggregated_at)
             SELECT d, 1, 1, '2027-03-03 02:15:00' FROM generate_series(CAST(:first AS date), CAST(:last AS date), INTERVAL '1 day') d",
            ['first' => $first, 'last' => $last],
        );
    }

    /**
     * @return array<string, int>
     */
    private function stored(): array
    {
        return array_map(intval(...), $this->connection->fetchAllKeyValue('SELECT CAST(month AS text), users FROM analytics_active_users_monthly ORDER BY month'));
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
