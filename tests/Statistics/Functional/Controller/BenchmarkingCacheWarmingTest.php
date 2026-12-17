<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Functional\Controller;

use App\Allocation\Domain\Enum\HospitalPermission;
use App\Allocation\Domain\HospitalPermissionMask;
use App\Allocation\Infrastructure\Factory\HospitalAccessGrantFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Statistics\Application\Message\WarmBenchmarkingCache;
use App\Statistics\Benchmarking\Application\BenchmarkingCacheWarmer;
use App\Tests\Statistics\Support\InsertsProjectionRowsTrait;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use App\User\Domain\Security\UserRole;
use Doctrine\Bundle\DoctrineBundle\DataCollector\DoctrineDataCollector;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * After the projection changed, the default view of the benchmarking page is warmed in a message (#2327). Fixture:
 * hospitals "Bench North" (owner A) and "Bench South" (owner B), 30 projection rows each in May 2026; "now" is
 * 15 June 2026, so the default period (last 12 months) covers them.
 *
 * A page request that hits the cache does not calculate: the distributions of the report are read with one
 * `GROUP BY GROUPING SETS` query over the projection (#2316), which the test counts.
 */
#[ResetDatabase]
final class BenchmarkingCacheWarmingTest extends WebTestCase
{
    use ClockSensitiveTrait;
    use Factories;
    use InsertsProjectionRowsTrait;

    private const string NOW = '2026-06-15 10:00:00';

    /** The query the page redirects a participant to. */
    private const string DEFAULT_VIEW = '/statistics/benchmarking?scope=my_hospitals&period=last_12_months&comparison_scope=hospital_cohort&comparison_period=all';

    private KernelBrowser $client;

    private User $northOwner;

    private User $southOwner;

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        self::mockTime(new \DateTimeImmutable(self::NOW));
        $this->northOwner = UserFactory::createOne(['roles' => [UserRole::USER, UserRole::PARTICIPANT], 'locale' => 'en']);
        $this->southOwner = UserFactory::createOne(['roles' => [UserRole::USER, UserRole::PARTICIPANT], 'locale' => 'en']);
        $north = HospitalFactory::createOne(['name' => 'Bench North', 'owner' => $this->northOwner, 'isParticipating' => true]);
        $south = HospitalFactory::createOne(['name' => 'Bench South', 'owner' => $this->southOwner, 'isParticipating' => true]);
        foreach ([(int) $north->getId(), (int) $south->getId()] as $hospitalId) {
            for ($day = 1; $day <= 30; ++$day) {
                $this->insertProjectionRow(sprintf('2026-05-%02d 10:00:00', $day), ['hospital_id' => $hospitalId]);
            }
        }
    }

    public function testThePageRedirectsAParticipantToTheWarmedView(): void
    {
        $this->client->loginUser($this->northOwner);

        $this->client->request(Request::METHOD_GET, '/statistics/benchmarking');

        self::assertResponseRedirects(self::DEFAULT_VIEW);
    }

    public function testWithoutWarmingThePageCalculates(): void
    {
        self::assertGreaterThan(0, $this->calculationsOfAFreshPageRequest($this->northOwner, static function (): void {
        }));
    }

    public function testAfterWarmingTheDefaultViewOfEveryParticipantIsACacheHit(): void
    {
        $warm = static function (): void {
            self::getContainer()->get(MessageBusInterface::class)->dispatch(new WarmBenchmarkingCache());
            self::assertQueuedMessageCount(1, 'async_priority_low', WarmBenchmarkingCache::class);
            self::assertSame(1, self::consumeQueuedMessages('async_priority_low'));
        };

        $north = $this->calculationsOfAFreshPageRequest($this->northOwner, $warm);
        $south = $this->calculationsOfAFreshPageRequest($this->southOwner, $warm);

        self::assertSame([0, 0], [$north, $south]);
    }

    public function testTheWarmerBuildsThePublicDefaultAndOneReportPerParticipant(): void
    {
        self::assertSame(3, self::getContainer()->get(BenchmarkingCacheWarmer::class)->warm());
    }

    public function testAGrantWithTheBenchmarkingPermissionIsWarmedToo(): void
    {
        $grantee = UserFactory::createOne(['roles' => [UserRole::USER, UserRole::PARTICIPANT], 'locale' => 'en']);
        HospitalAccessGrantFactory::createOne([
            'hospital' => HospitalFactory::find(['name' => 'Bench North']),
            'user' => $grantee,
            'permissions' => HospitalPermissionMask::fromPermissions([HospitalPermission::View, HospitalPermission::Statistics, HospitalPermission::Benchmarking]),
            'createdBy' => $this->northOwner,
        ]);

        // Public default, both owners and the grantee.
        self::assertSame(4, self::getContainer()->get(BenchmarkingCacheWarmer::class)->warm());
    }

    public function testAGrantWithoutTheBenchmarkingPermissionIsNotWarmed(): void
    {
        HospitalAccessGrantFactory::createOne([
            'hospital' => HospitalFactory::find(['name' => 'Bench North']),
            'user' => UserFactory::createOne(['roles' => [UserRole::USER, UserRole::PARTICIPANT], 'locale' => 'en']),
            'permissions' => HospitalPermissionMask::fromPermissions([HospitalPermission::View, HospitalPermission::Statistics]),
            'createdBy' => $this->northOwner,
        ]);

        self::assertSame(3, self::getContainer()->get(BenchmarkingCacheWarmer::class)->warm());
    }

    public function testARunForAnOlderProjectionVersionStopsAtOnce(): void
    {
        // The projection changed after the message was queued: the next change's run warms instead.
        self::assertSame(0, self::getContainer()->get(BenchmarkingCacheWarmer::class)->warm(version: 'an older version'));
    }

    public function testTheWarmerStopsAtItsLimit(): void
    {
        self::assertSame(1, self::getContainer()->get(BenchmarkingCacheWarmer::class)->warm(1));
    }

    /**
     * A fresh kernel (empty array cache), $prepare, then one request of the default view; counts the distribution
     * queries over the projection.
     */
    private function calculationsOfAFreshPageRequest(User $user, \Closure $prepare): int
    {
        self::ensureKernelShutdown();
        $this->client = self::createClient();
        self::mockTime(new \DateTimeImmutable(self::NOW));
        $this->client->loginUser($user);
        $prepare();
        self::getContainer()->get('doctrine.debug_data_holder')->reset();
        $this->client->enableProfiler();

        $this->client->request(Request::METHOD_GET, self::DEFAULT_VIEW);

        self::assertResponseIsSuccessful();
        $profile = $this->client->getProfile();
        self::assertNotFalse($profile);
        $collector = $profile->getCollector('db');
        self::assertInstanceOf(DoctrineDataCollector::class, $collector);
        $calculations = 0;
        foreach ($collector->getQueries() as $queries) {
            foreach ($queries as $query) {
                $calculations += str_contains((string) $query['sql'], 'GROUP BY GROUPING SETS') ? 1 : 0;
            }
        }

        return $calculations;
    }
}
