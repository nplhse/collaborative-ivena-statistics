<?php

declare(strict_types=1);

namespace App\Tests\Content\Integration\Application\Dashboard;

use App\Allocation\Infrastructure\Factory\AllocationFactory;
use App\Allocation\Infrastructure\Factory\AssignmentFactory;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\IndicationNormalizedFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\Allocation\Infrastructure\Factory\OccasionFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Content\Application\Dashboard\DashboardMetricsService;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Statistics\Infrastructure\Query\PlatformAllocationCounts;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\Tests\Support\Statistics\RefreshesStatisticsFunctionalDataTrait;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

use function Zenstruck\Foundry\Persistence\flush_after;

final class DashboardMetricsServiceTest extends DatabaseKernelTestCase
{
    use ClockSensitiveTrait;
    use RefreshesStatisticsFunctionalDataTrait;

    /** Now (2026-05-15 10:00 in Berlin) − 30 days, already a full hour. */
    private const string WINDOW_START = '2026-04-15 10:00:00 Europe/Berlin';

    /** The window start one hour later, after the clock moves to 11:00. */
    private const string NEXT_WINDOW_START = '2026-04-15 11:00:00 Europe/Berlin';

    #[\Override]
    protected function setUp(): void
    {
        self::mockTime('2026-05-15 10:00:00 Europe/Berlin');
        $this->deleteCachedCounts();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->deleteCachedCounts();
        parent::tearDown();
    }

    public function testComputesTotalsAndLast30DaysDeltas(): void
    {
        $old = new \DateTimeImmutable('2026-04-05 10:00:00');
        $recent = new \DateTimeImmutable('2026-05-13 10:00:00');
        $userOld = UserFactory::createOne([
            'username' => 'metrics-old',
            'createdAt' => $old,
        ]);
        UserFactory::createOne([
            'username' => 'metrics-new',
            'createdAt' => $recent,
        ]);

        $state = StateFactory::createOne(['name' => 'Metrics State', 'createdBy' => $userOld]);
        $dispatchArea = DispatchAreaFactory::createOne([
            'name' => 'Metrics Dispatch',
            'createdBy' => $userOld,
            'state' => $state,
        ]);
        $hospitalOld = HospitalFactory::createOne([
            'name' => 'Metrics Hospital Old',
            'createdBy' => $userOld,
            'owner' => $userOld,
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'isParticipating' => true,
            'createdAt' => $old,
        ]);
        $hospitalNew = HospitalFactory::createOne([
            'name' => 'Metrics Hospital New',
            'createdBy' => $userOld,
            'owner' => $userOld,
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'isParticipating' => true,
            'createdAt' => $recent,
        ]);
        HospitalFactory::createOne([
            'name' => 'Metrics Hospital Inactive',
            'createdBy' => $userOld,
            'owner' => $userOld,
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'isParticipating' => false,
            'createdAt' => $recent,
        ]);

        SpecialityFactory::createOne(['name' => 'Metrics Spec', 'createdBy' => $userOld]);
        DepartmentFactory::createOne(['name' => 'Metrics Dept', 'createdBy' => $userOld]);
        AssignmentFactory::createOne(['name' => 'Metrics Assign', 'createdBy' => $userOld]);
        OccasionFactory::createOne(['name' => 'Metrics Occ', 'createdBy' => $userOld]);
        IndicationRawFactory::createOne(['name' => 'Metrics Raw', 'createdBy' => $userOld]);
        IndicationNormalizedFactory::createOne(['name' => 'Metrics Norm', 'createdBy' => $userOld]);

        $importOld = ImportFactory::createOne([
            'name' => 'Metrics Import Old',
            'createdBy' => $userOld,
            'hospital' => $hospitalOld,
            'createdAt' => $old,
        ]);
        $importNew = ImportFactory::createOne([
            'name' => 'Metrics Import New',
            'createdBy' => $userOld,
            'hospital' => $hospitalNew,
            'createdAt' => $recent,
        ]);

        flush_after(static function () use ($old, $recent, $importOld, $importNew, $hospitalOld, $hospitalNew, $state, $dispatchArea): void {
            AllocationFactory::createMany(3, [
                'createdAt' => $old,
                'import' => $importOld,
                'hospital' => $hospitalOld,
                'state' => $state,
                'dispatchArea' => $dispatchArea,
            ]);
            AllocationFactory::createMany(2, [
                'createdAt' => $recent,
                'import' => $importNew,
                'hospital' => $hospitalNew,
                'state' => $state,
                'dispatchArea' => $dispatchArea,
            ]);
            AllocationFactory::createMany(4, [
                'createdAt' => $old,
                'import' => $importNew,
                'hospital' => $hospitalNew,
                'state' => $state,
                'dispatchArea' => $dispatchArea,
            ]);
        });
        $this->rebuildProjectionForImports([(int) $importOld->getId(), (int) $importNew->getId()]);

        $metrics = self::getContainer()->get(DashboardMetricsService::class)->get();

        $byKey = array_column($metrics->items, null, 'key');
        self::assertSame(9, $byKey['allocations']->value);
        self::assertSame(6, $byKey['allocations']->deltaLast30Days);
        self::assertSame('app_explore_allocation_list', $byKey['allocations']->routeName);
        self::assertSame(2, $byKey['hospitals']->value);
        self::assertSame(1, $byKey['hospitals']->deltaLast30Days);
        self::assertSame('app_explore_hospital_list', $byKey['hospitals']->routeName);
        self::assertSame(['participating' => '1'], $byKey['hospitals']->routeParams);
        self::assertSame(2, $byKey['users']->value);
        self::assertSame(1, $byKey['users']->deltaLast30Days);
        self::assertSame('app_explore_user_list', $byKey['users']->routeName);
        self::assertSame(2, $byKey['imports']->value);
        self::assertSame(1, $byKey['imports']->deltaLast30Days);
        self::assertSame('app_import_index', $byKey['imports']->routeName);
    }

    public function testAllocationCountsAreTakenFromTheCache(): void
    {
        self::getContainer()->get(CacheInterface::class)->get($this->cacheKey(self::WINDOW_START), static fn (): PlatformAllocationCounts => new PlatformAllocationCounts(9, 6));

        $metrics = self::getContainer()->get(DashboardMetricsService::class)->get();

        $allocations = array_column($metrics->items, null, 'key')['allocations'];
        self::assertSame(9, $allocations->value, 'no allocation exists, the count comes from the cache');
        self::assertSame(6, $allocations->deltaLast30Days);
    }

    public function testComputedAllocationCountsAreCached(): void
    {
        $service = self::getContainer()->get(DashboardMetricsService::class);

        $service->get();

        self::assertEquals(
            new PlatformAllocationCounts(0, 0),
            self::getContainer()->get(CacheInterface::class)->get($this->cacheKey(self::WINDOW_START), static fn (): string => 'not cached'),
        );
    }

    public function testHospitalDeltaUsesParticipatingSinceNotCreatedAt(): void
    {
        $old = new \DateTimeImmutable('2026-04-05 10:00:00');
        $recent = new \DateTimeImmutable('2026-05-13 10:00:00');
        $user = UserFactory::createOne(['username' => 'metrics-since']);
        $state = StateFactory::createOne(['name' => 'Since State', 'createdBy' => $user]);
        $dispatchArea = DispatchAreaFactory::createOne([
            'name' => 'Since Dispatch',
            'createdBy' => $user,
            'state' => $state,
        ]);

        HospitalFactory::createOne([
            'name' => 'Old Catalog Recent Join',
            'createdBy' => $user,
            'owner' => $user,
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'isParticipating' => true,
            'createdAt' => $old,
            'participatingSince' => $recent,
        ]);
        HospitalFactory::createOne([
            'name' => 'Recent Catalog Old Join',
            'createdBy' => $user,
            'owner' => $user,
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'isParticipating' => true,
            'createdAt' => $recent,
            'participatingSince' => $old,
        ]);
        HospitalFactory::createOne([
            'name' => 'Recent But Not Participating',
            'createdBy' => $user,
            'owner' => $user,
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'isParticipating' => false,
            'createdAt' => $recent,
            'participatingSince' => $recent,
        ]);

        $metrics = self::getContainer()->get(DashboardMetricsService::class)->get();

        $hospitals = array_column($metrics->items, null, 'key')['hospitals'];
        self::assertSame(2, $hospitals->value);
        self::assertSame(1, $hospitals->deltaLast30Days);
    }

    public function testWindowStartIsRoundedDownToTheFullHourInBerlin(): void
    {
        self::mockTime('2026-05-15 10:59:00 Europe/Berlin');
        UserFactory::createOne(['username' => 'at-window-start', 'createdAt' => new \DateTimeImmutable(self::WINDOW_START)]);
        UserFactory::createOne(['username' => 'before-window-start', 'createdAt' => new \DateTimeImmutable('2026-04-15 09:59:59 Europe/Berlin')]);

        $metrics = self::getContainer()->get(DashboardMetricsService::class)->get();

        // Now − 30 days is 2026-04-15 10:59; the window starts at 10:00, so the user created at 10:00 counts.
        $users = array_column($metrics->items, null, 'key')['users'];
        self::assertSame(2, $users->value);
        self::assertSame(1, $users->deltaLast30Days);
        self::assertEquals(
            new PlatformAllocationCounts(0, 0),
            self::getContainer()->get(CacheInterface::class)->get($this->cacheKey(self::WINDOW_START), static fn (): string => 'not cached'),
            'the allocation counts are cached under the rounded window start',
        );
    }

    public function testRemovedAccountsAreNoUsers(): void
    {
        self::mockTime('2026-05-15 10:59:00 Europe/Berlin');
        UserFactory::createOne(['username' => 'active-old', 'createdAt' => new \DateTimeImmutable('2026-01-01 10:00:00 Europe/Berlin')]);
        UserFactory::createOne(['username' => 'active-new', 'createdAt' => new \DateTimeImmutable('2026-05-01 10:00:00 Europe/Berlin')]);
        $removed = UserFactory::createOne(['username' => 'removed-new', 'createdAt' => new \DateTimeImmutable('2026-05-02 10:00:00 Europe/Berlin')]);
        $removed->pseudonymise('!removed', new \DateTimeImmutable('2026-05-10 10:00:00 Europe/Berlin'));
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        $users = array_column(self::getContainer()->get(DashboardMetricsService::class)->get()->items, null, 'key')['users'];

        // Two active accounts, one of them created within the 30 days; the removed one counts nowhere.
        self::assertSame([2, 1], [$users->value, $users->deltaLast30Days]);
    }

    public function testCachedAllocationCountsFollowTheWindowStart(): void
    {
        self::getContainer()->get(CacheInterface::class)->get($this->cacheKey(self::WINDOW_START), static fn (): PlatformAllocationCounts => new PlatformAllocationCounts(9, 6));
        $service = self::getContainer()->get(DashboardMetricsService::class);
        self::mockTime('2026-05-15 10:59:59 Europe/Berlin');
        $sameHour = array_column($service->get()->items, null, 'key')['allocations'];
        self::mockTime('2026-05-15 11:00:00 Europe/Berlin');

        $nextHour = array_column($service->get()->items, null, 'key')['allocations'];

        self::assertSame(6, $sameHour->deltaLast30Days, 'within the same hour the cached counts are used');
        self::assertSame(0, $nextHour->deltaLast30Days, 'a new window start computes the counts again; no allocation exists');
        self::assertSame(0, $nextHour->value);
    }

    public function testRejectsUnexpectedCachedAllocationPayload(): void
    {
        self::getContainer()->get(CacheInterface::class)->get($this->cacheKey(self::WINDOW_START), static function (ItemInterface $item): string {
            $item->expiresAfter(3600);

            return 'invalid';
        });

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageIsOrContains('unexpected type');

        self::getContainer()->get(DashboardMetricsService::class)->get();
    }

    private function cacheKey(string $windowStart): string
    {
        return 'dashboard.allocation_counts.'.new \DateTimeImmutable($windowStart)->getTimestamp();
    }

    private function deleteCachedCounts(): void
    {
        $cache = self::getContainer()->get(CacheInterface::class);
        $cache->delete($this->cacheKey(self::WINDOW_START));
        $cache->delete($this->cacheKey(self::NEXT_WINDOW_START));
    }
}
