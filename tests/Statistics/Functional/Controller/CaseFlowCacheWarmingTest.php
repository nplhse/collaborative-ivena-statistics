<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Functional\Controller;

use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Statistics\Application\Message\WarmCaseFlowCache;
use App\Statistics\CaseFlow\Application\CaseFlowCacheWarmer;
use App\Tests\Statistics\Support\InsertsProjectionRowsTrait;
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
 * After the projection changed, the public view of Case Flow is warmed in a message (#2346). Fixture: three hospitals
 * in three dispatch areas, 20 projection rows each in May 2026; "now" is 15 June 2026, so the last 12 months cover them.
 * Three hospitals with equal shares let the public view pass the comparison rule (#2529), so the page calculates.
 *
 * A page request that hits the cache does not calculate: the regional metrics of Case Flow are read with one query
 * that selects `regional_cases`, which the test counts.
 */
#[ResetDatabase]
final class CaseFlowCacheWarmingTest extends WebTestCase
{
    use ClockSensitiveTrait;
    use Factories;
    use InsertsProjectionRowsTrait;

    private const string NOW = '2026-06-15 10:00:00';

    private KernelBrowser $client;

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        self::mockTime(new \DateTimeImmutable(self::NOW));
        $state = StateFactory::createOne();
        foreach (['Warm Flow North', 'Warm Flow South', 'Warm Flow East'] as $name) {
            $area = DispatchAreaFactory::createOne(['name' => $name, 'state' => $state]);
            $hospital = HospitalFactory::createOne(['state' => $state, 'dispatchArea' => $area]);
            for ($day = 1; $day <= 20; ++$day) {
                $this->insertProjectionRow(sprintf('2026-05-%02d 10:00:00', $day), [
                    'hospital_id' => (int) $hospital->getId(),
                    'dispatch_area_id' => (int) $area->getId(),
                    'state_id' => (int) $state->getId(),
                ]);
            }
        }
    }

    public function testWithoutWarmingThePublicViewCalculates(): void
    {
        self::assertGreaterThan(0, $this->calculationsOfAFreshPageRequest('last_12_months', static function (): void {
        }));
    }

    public function testAfterWarmingThePublicViewsOfBothPeriodsAreCacheHits(): void
    {
        $warm = static function (): void {
            self::getContainer()->get(MessageBusInterface::class)->dispatch(new WarmCaseFlowCache());
            self::assertQueuedMessageCount(1, 'async_priority_low', WarmCaseFlowCache::class);
            self::assertSame(1, self::consumeQueuedMessages('async_priority_low'));
        };

        self::assertSame(
            [0, 0],
            [$this->calculationsOfAFreshPageRequest('last_12_months', $warm), $this->calculationsOfAFreshPageRequest('all', $warm)],
        );
    }

    public function testTheWarmerBuildsBothPeriods(): void
    {
        self::assertSame(2, self::getContainer()->get(CaseFlowCacheWarmer::class)->warm());
    }

    public function testARunForAnOlderProjectionVersionStopsAtOnce(): void
    {
        self::assertSame(0, self::getContainer()->get(CaseFlowCacheWarmer::class)->warm('an older version'));
    }

    /**
     * A fresh kernel (empty array cache), $prepare, then one request of the public view; counts the regional metrics
     * queries.
     */
    private function calculationsOfAFreshPageRequest(string $period, \Closure $prepare): int
    {
        self::ensureKernelShutdown();
        $this->client = self::createClient();
        self::mockTime(new \DateTimeImmutable(self::NOW));
        $this->client->loginUser(UserFactory::createOne(['roles' => [UserRole::USER], 'locale' => 'en']));
        $prepare();
        self::getContainer()->get('doctrine.debug_data_holder')->reset();
        $this->client->enableProfiler();

        $this->client->request(Request::METHOD_GET, '/statistics/case-flow?scope=public&period='.$period);

        self::assertResponseIsSuccessful();
        $profile = $this->client->getProfile();
        self::assertNotFalse($profile);
        $collector = $profile->getCollector('db');
        self::assertInstanceOf(DoctrineDataCollector::class, $collector);
        $calculations = 0;
        foreach ($collector->getQueries() as $queries) {
            foreach ($queries as $query) {
                $calculations += str_contains((string) $query['sql'], 'AS regional_cases') ? 1 : 0;
            }
        }

        return $calculations;
    }
}
