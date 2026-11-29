<?php

declare(strict_types=1);

namespace App\Tests\Analytics\Integration\Repository;

use App\Analytics\Domain\Entity\AnalyticsRequest;
use App\Analytics\Domain\Enum\BrowserFamily;
use App\Analytics\Domain\Enum\DeviceType;
use App\Analytics\Domain\Enum\FeatureArea;
use App\Analytics\Infrastructure\Repository\AnalyticsRequestRepository;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * Today is 19.11.2026 (Berlin).
 */
final class AnalyticsRequestRepositoryTest extends DatabaseKernelTestCase
{
    use ClockSensitiveTrait;

    private AnalyticsRequestRepository $repository;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        self::mockTime('2026-11-19 10:00:00');
        $this->repository = self::getContainer()->get(AnalyticsRequestRepository::class);
    }

    /**
     * Windows of the live snapshot: DAU from today 00:00, WAU and sessions from 13.11. 00:00 (7 days including
     * today), MAU from 21.10. 00:00 (30 days including today).
     *
     * | Time                | User key | Session   |
     * |---------------------|----------|-----------|
     * | 19.11. 08:00        | user-a   | session-1 |
     * | 19.11. 08:30        | user-a   | session-1 | the same user and session again
     * | 19.11. 09:00        | –        | session-2 | anonymous
     * | 13.11. 00:00:00     | user-b   | session-3 | first moment of the 7-day window
     * | 12.11. 23:59:59     | user-c   | session-4 | before the 7-day window
     * | 21.10. 00:00:00     | user-d   | session-5 | first moment of the 30-day window
     * | 20.10. 23:59:59     | user-e   | session-6 | before the 30-day window
     */
    #[DataProvider('provideRetentionSnapshotFields')]
    public function testRetentionSnapshotCountsDistinctKeysInsideEachWindow(string $field, int $expected): void
    {
        $this->saveVisit('2026-11-19 08:00:00', 'user-a', 'session-1');
        $this->saveVisit('2026-11-19 08:30:00', 'user-a', 'session-1');
        $this->saveVisit('2026-11-19 09:00:00', null, 'session-2');
        $this->saveVisit('2026-11-13 00:00:00', 'user-b', 'session-3');
        $this->saveVisit('2026-11-12 23:59:59', 'user-c', 'session-4');
        $this->saveVisit('2026-10-21 00:00:00', 'user-d', 'session-5');
        $this->saveVisit('2026-10-20 23:59:59', 'user-e', 'session-6');

        $snapshot = $this->repository->retentionSnapshot();

        self::assertSame($expected, $snapshot[$field]);
    }

    /**
     * @return iterable<string, array{0: string, 1: int}>
     */
    public static function provideRetentionSnapshotFields(): iterable
    {
        yield 'DAU: a' => ['dau', 1];
        yield 'WAU: a, b' => ['wau', 2];
        yield 'MAU: a, b, c, d' => ['mau', 4];
        yield 'sessions of the last 7 days: 1, 2, 3' => ['sessionsLast7Days', 3];
    }

    /**
     * The count, route, feature area and authentication methods of the repository have no caller in src (#1914);
     * this test stays as it was until that issue decides about them.
     */
    public function testUnusedReadMethodsCountRoutesAreasAndAuthentication(): void
    {
        $today = $this->repository->startOfToday()->modify('+12 hours');
        $session = 'session-agg-1';
        $userKey = 'user-key-agg-1';

        $this->saveRequest(
            occurredAt: $today->modify('-10 minutes'),
            routeName: 'app_stats_dashboard',
            featureArea: FeatureArea::Dashboard,
            isAuthenticated: true,
            userRole: 'ROLE_PARTICIPANT',
            analyticsUserKey: $userKey,
            sessionKey: $session,
        );
        $this->saveRequest(
            occurredAt: $today->modify('-8 minutes'),
            routeName: 'app_stats_analysis_explorer',
            featureArea: FeatureArea::Analysis,
            isAuthenticated: true,
            userRole: 'ROLE_PARTICIPANT',
            analyticsUserKey: $userKey,
            sessionKey: $session,
        );
        $this->saveRequest(
            occurredAt: $today->modify('-5 minutes'),
            routeName: 'app_explore_allocation',
            featureArea: FeatureArea::Explore,
            isAuthenticated: false,
            userRole: null,
            analyticsUserKey: null,
            sessionKey: $session,
        );

        for ($i = 0; $i < 5; ++$i) {
            $this->saveRequest(
                occurredAt: $today->modify(sprintf('-%d minutes', 20 + $i)),
                routeName: 'app_stats_analysis_explorer',
                featureArea: FeatureArea::Analysis,
                isAuthenticated: true,
                userRole: 'ROLE_ADMIN',
                analyticsUserKey: 'user-key-agg-2',
                sessionKey: 'session-agg-2',
            );
        }

        self::assertGreaterThanOrEqual(8, $this->repository->countToday());
        self::assertGreaterThanOrEqual(8, $this->repository->countLast7Days());
        self::assertGreaterThanOrEqual(8, $this->repository->countLast30Days());

        $from = $this->repository->daysAgo(6);

        $topRoutes = $this->repository->topRoutesSince($from);
        self::assertNotEmpty($topRoutes);
        self::assertSame('app_stats_analysis_explorer', $topRoutes[0]['routeName']);
        self::assertGreaterThanOrEqual(6, $topRoutes[0]['requestCount']);

        $areas = $this->repository->featureAreaDistributionSince($from);
        self::assertNotEmpty($areas);
        $areaNames = array_column($areas, 'featureArea');
        self::assertContains('analysis', $areaNames);
        self::assertContains('dashboard', $areaNames);

        $authSplit = $this->repository->authenticationSplitSince($from);
        self::assertGreaterThanOrEqual(7, $authSplit['authenticated']);
        self::assertGreaterThanOrEqual(1, $authSplit['anonymous']);
    }

    private function saveRequest(
        \DateTimeImmutable $occurredAt,
        ?string $routeName,
        FeatureArea $featureArea,
        bool $isAuthenticated,
        ?string $userRole,
        ?string $analyticsUserKey,
        ?string $sessionKey,
    ): void {
        $this->repository->save(new AnalyticsRequest(
            occurredAt: $occurredAt,
            routeName: $routeName,
            featureArea: $featureArea,
            httpStatus: 200,
            isAuthenticated: $isAuthenticated,
            userRole: $userRole,
            analyticsUserKey: $analyticsUserKey,
            visitorKey: 'visitor-agg-1',
            sessionKey: $sessionKey,
            browserFamily: BrowserFamily::Chrome,
            deviceType: DeviceType::Desktop,
        ));
    }

    private function saveVisit(string $berlinTime, ?string $userKey, string $sessionKey): void
    {
        $this->saveRequest(
            occurredAt: new \DateTimeImmutable($berlinTime, new \DateTimeZone('Europe/Berlin')),
            routeName: 'app_stats_dashboard',
            featureArea: FeatureArea::Dashboard,
            isAuthenticated: null !== $userKey,
            userRole: null !== $userKey ? 'ROLE_PARTICIPANT' : null,
            analyticsUserKey: $userKey,
            sessionKey: $sessionKey,
        );
    }
}
