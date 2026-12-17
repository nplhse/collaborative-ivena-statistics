<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Functional\Controller;

use App\Allocation\Domain\Enum\HospitalPermission;
use App\Allocation\Domain\HospitalPermissionMask;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalAccessGrantFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Statistics\Application\Contract\ClosureVolumeProjectionRebuildInterface;
use App\Statistics\Application\Contract\HospitalAccessInterface;
use App\Statistics\Application\Message\WarmClosureVolumeBurdenCache;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeBurdenWarmer;
use App\Tests\Statistics\Support\DenyingHospitalScopeAccess;
use App\Tests\Statistics\Support\RebuildsClosureAnalysis;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use App\User\Domain\Security\UserRole;
use Doctrine\Bundle\DoctrineBundle\DataCollector\DoctrineDataCollector;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * After a closure volume rebuild, the default overview of the volume burden is warmed in a message (#1012). Fixture:
 * hospital "Warm North" (owner and a grantee with the Statistics permission) and hospital "Warm South" (another owner),
 * one closure each on 1 May 2026; "now" is 15 June 2026, so the default period (last 12 months) covers both.
 *
 * A frame request that hits the cache does not calculate: every calculation starts with the existence check
 * `ClosureVolumeProjectionQuery::hasRows()` (`… FROM closure_volume_hour WHERE hospital_id IN …`), which the test counts.
 */
#[ResetDatabase]
final class ClosureVolumeBurdenWarmingTest extends WebTestCase
{
    use ClockSensitiveTrait;
    use Factories;
    use RebuildsClosureAnalysis;

    private const string NOW = '2026-06-15 10:00:00';

    private KernelBrowser $client;

    private User $northOwner;

    private User $northGrantee;

    private User $southOwner;

    private int $northId;

    private int $southId;

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->followRedirects(true);
        self::mockTime(new \DateTimeImmutable(self::NOW));
        $this->northOwner = UserFactory::createOne(['roles' => [UserRole::USER, UserRole::PARTICIPANT], 'locale' => 'en']);
        $this->northGrantee = UserFactory::createOne(['roles' => [UserRole::USER, UserRole::PARTICIPANT], 'locale' => 'en']);
        $this->southOwner = UserFactory::createOne(['roles' => [UserRole::USER, UserRole::PARTICIPANT], 'locale' => 'en']);
        $this->northId = $this->seedClosure($this->northOwner, 'Warm North', 'warm-north');
        $this->southId = $this->seedClosure($this->southOwner, 'Warm South', 'warm-south');
        HospitalAccessGrantFactory::createOne([
            'hospital' => HospitalFactory::find($this->northId),
            'user' => $this->northGrantee,
            'permissions' => HospitalPermissionMask::fromPermissions([HospitalPermission::View, HospitalPermission::Statistics]),
            'createdBy' => $this->northOwner,
        ]);
    }

    public function testTheRebuildQueuesTheWarming(): void
    {
        $this->rebuild([$this->northId]);

        self::assertQueuedMessageCount(1, 'async_priority_low', WarmClosureVolumeBurdenCache::class);
        $message = self::getQueuedMessages('async_priority_low')[0]->getMessage();
        self::assertInstanceOf(WarmClosureVolumeBurdenCache::class, $message);
        self::assertSame([$this->northId], $message->hospitalIds);
    }

    public function testWithoutWarmingTheFrameCalculates(): void
    {
        $frameUrl = $this->frameUrl($this->northOwner);

        $calculations = $this->burdenCalculationsOfAFreshFrameRequest($this->northOwner, $frameUrl, function (): void {
            $this->rebuild();
        });

        self::assertGreaterThan(0, $calculations);
    }

    public function testAfterWarmingTheDefaultFramesOfOwnerAndGranteeAreCacheHits(): void
    {
        $ownerFrame = $this->frameUrl($this->northOwner);
        $granteeFrame = $this->frameUrl($this->northGrantee);
        $rebuildAndWarm = function (): void {
            $this->rebuild();
            $this->warm();
        };

        $ownerCalculations = $this->burdenCalculationsOfAFreshFrameRequest($this->northOwner, $ownerFrame, $rebuildAndWarm);
        $granteeCalculations = $this->burdenCalculationsOfAFreshFrameRequest($this->northGrantee, $granteeFrame, $rebuildAndWarm);

        self::assertSame([0, 0], [$ownerCalculations, $granteeCalculations]);
    }

    public function testAfterWarmingTheOverviewAnalysisAndDurationAreCacheHits(): void
    {
        $rebuild = function (): void {
            $this->rebuild();
        };
        $rebuildAndWarm = function (): void {
            $this->rebuild();
            $this->warm();
        };
        $calculations = [];
        foreach (['stats-closure-analysis', 'stats-closure-duration'] as $frameId) {
            $frameUrl = $this->frameUrl($this->northOwner, $frameId);
            foreach (['cold' => $rebuild, 'warm' => $rebuildAndWarm] as $state => $prepare) {
                $calculations[$frameId.' '.$state] = $this->calculationsOfAFreshFrameRequest($this->northOwner, $frameUrl, $prepare, 'turbo-frame#'.$frameId, 'raw_scoped AS (');
            }
        }

        self::assertGreaterThan(0, $calculations['stats-closure-analysis cold']);
        self::assertGreaterThan(0, $calculations['stats-closure-duration cold']);
        self::assertSame(0, $calculations['stats-closure-analysis warm']);
        self::assertSame(0, $calculations['stats-closure-duration warm']);
    }

    public function testARebuildOfOneHospitalRewarmsOnlyItsUsers(): void
    {
        $southFrame = $this->frameUrl($this->southOwner);
        $northFrame = $this->frameUrl($this->northOwner);
        // A full rebuild and warming, then a rebuild of the south: it clears the whole cache and queues the south only.
        $rebuildSouthAfterAll = function (): void {
            $this->rebuild();
            $this->warm();
            $this->rebuild([$this->southId]);
            $this->warm();
        };

        $southCalculations = $this->burdenCalculationsOfAFreshFrameRequest($this->southOwner, $southFrame, $rebuildSouthAfterAll);
        $northCalculations = $this->burdenCalculationsOfAFreshFrameRequest($this->northOwner, $northFrame, $rebuildSouthAfterAll);

        self::assertSame(0, $southCalculations);
        self::assertGreaterThan(0, $northCalculations);
    }

    public function testWarmsOneEntryPerHospitalOfSingleHospitalUsers(): void
    {
        $this->rebuild();

        $warmed = $this->warmer()->warm(null);

        // Each user sees one hospital, so their default overview, "my hospitals" and the hospital scope end in the same
        // canonical scope; owner and grantee of the north share it: one entry for the north, one for the south.
        self::assertSame(2, $warmed);
    }

    public function testWarmsAtMostTheLimit(): void
    {
        $this->rebuild();

        $warmed = $this->warmer()->warm(null, limit: 1);

        self::assertSame(1, $warmed);
    }

    public function testStopsWhileAClosureRebuildIsPending(): void
    {
        $this->rebuild();
        // Written directly: requestVolume() would run the rebuild at once (its message is synchronous in tests).
        self::getContainer()->get(Connection::class)->executeStatement(
            "INSERT INTO closure_rebuild_request (kind, hospital_id, requested_at) VALUES ('volume', :hospital, :now)",
            ['hospital' => $this->northId, 'now' => self::NOW],
        );

        $warmed = $this->warmer()->warm(null);

        self::assertSame(0, $warmed);
    }

    public function testSkipsAHospitalThatNoLongerExists(): void
    {
        $this->rebuild();

        $warmed = $this->warmer()->warm([$this->southId + 1000]);

        self::assertSame(0, $warmed);
    }

    public function testSkipsUsersWhoMayNotSelectTheHospitalScope(): void
    {
        // Owner and grantee always pass this check today; the warmer still asks it, like the hospital scope of the page.
        self::getContainer()->set(HospitalAccessInterface::class, new DenyingHospitalScopeAccess());
        $this->rebuild();

        $warmed = $this->warmer()->warm(null);

        self::assertSame(0, $warmed);
    }

    private function warmer(): ClosureVolumeBurdenWarmer
    {
        return self::getContainer()->get(ClosureVolumeBurdenWarmer::class);
    }

    /**
     * @param list<int>|null $hospitalIds
     */
    private function rebuild(?array $hospitalIds = null): void
    {
        self::getContainer()->get(ClosureVolumeProjectionRebuildInterface::class)->rebuild(hospitalIds: $hospitalIds);
    }

    /**
     * Handles the warming the rebuild queued, as a worker would.
     */
    private function warm(): void
    {
        self::assertSame(1, self::consumeQueuedMessages('async_priority_low'));
    }

    /**
     * The volume burden frame of the overview as the page links it: the overview without parameters redirects to the
     * user's scope and renders the frame URL.
     */
    private function frameUrl(User $user, string $frameId = 'stats-closure-volume-burden'): string
    {
        $this->client->loginUser($user);
        $crawler = $this->client->request(Request::METHOD_GET, '/statistics/closure-analytics');
        self::assertResponseIsSuccessful();
        $frameUrl = $crawler->filter('turbo-frame#'.$frameId)->attr('src');
        self::assertNotNull($frameUrl);

        return $frameUrl;
    }

    /**
     * Runs $prepare in a fresh kernel and then the frame request as its first request, and counts the burden
     * calculations of that request (their existence check on the volume projection). The test kernel resets its services (the array cache pools included)
     * before every request after the first, so only the first request of a kernel sees what $prepare cached; in
     * production the pool is shared by all processes.
     */
    private function burdenCalculationsOfAFreshFrameRequest(User $user, string $frameUrl, \Closure $prepare): int
    {
        return $this->calculationsOfAFreshFrameRequest(
            $user,
            $frameUrl,
            $prepare,
            'turbo-frame#stats-closure-volume-burden [data-testid="stats-closure-kpi-deviation"]',
            'FROM closure_volume_hour WHERE hospital_id IN',
        );
    }

    /**
     * Like {@see burdenCalculationsOfAFreshFrameRequest()} for any frame: counts the queries that contain $sqlNeedle.
     */
    private function calculationsOfAFreshFrameRequest(User $user, string $frameUrl, \Closure $prepare, string $selector, string $sqlNeedle): int
    {
        self::ensureKernelShutdown();
        $this->client = self::createClient();
        $this->client->followRedirects(true);
        self::mockTime(new \DateTimeImmutable(self::NOW));
        $this->client->loginUser($user);
        $prepare();
        // The profile of the first request would include the queries of $prepare.
        self::getContainer()->get('doctrine.debug_data_holder')->reset();
        $this->client->enableProfiler();

        $this->client->request(Request::METHOD_GET, $frameUrl);

        self::assertResponseIsSuccessful();
        self::assertSelectorExists($selector);
        $profile = $this->client->getProfile();
        self::assertNotFalse($profile);
        $collector = $profile->getCollector('db');
        self::assertInstanceOf(DoctrineDataCollector::class, $collector);
        $calculations = 0;
        foreach ($collector->getQueries() as $queries) {
            foreach ($queries as $query) {
                $calculations += str_contains((string) $query['sql'], $sqlNeedle) ? 1 : 0;
            }
        }

        return $calculations;
    }

    private function seedClosure(User $owner, string $hospitalName, string $groupId): int
    {
        $state = StateFactory::createOne();
        $dispatch = DispatchAreaFactory::createOne(['state' => $state]);
        $hospital = HospitalFactory::createOne([
            'name' => $hospitalName,
            'state' => $state,
            'dispatchArea' => $dispatch,
            'owner' => $owner,
            'createdBy' => $owner,
        ]);
        $speciality = SpecialityFactory::createOne();
        $department = DepartmentFactory::createOne();
        $import = ImportFactory::createOne(['hospital' => $hospital, 'createdBy' => $owner]);
        self::getContainer()->get(Connection::class)->insert('closure_interval', [
            'hospital_id' => $hospital->getId(),
            'import_id' => $import->getId(),
            'speciality_id' => $speciality->getId(),
            'department_id' => $department->getId(),
            'starts_at' => '2026-05-01 10:00:00',
            'ends_at' => '2026-05-01 12:00:00',
            'care_level' => 'emergency',
            'reason' => 'no_bed_capacity',
            'facility_kind' => 'clinic',
            'closure_unit' => $hospitalName.' unit',
            'source_group_id' => $groupId,
            'source_recorded_at' => '2026-05-01 09:00:00',
            'source_changed_at' => '2026-05-01 09:00:00',
        ]);
        $this->rebuildClosureAnalysis();

        return (int) $hospital->getId();
    }
}
