<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Functional\Controller;

use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Statistics\Application\Message\WarmPublicViewsCache;
use App\Statistics\Infrastructure\Cache\PublicViewsCacheWarmer;
use App\Tests\Statistics\Support\InsertsProjectionRowsTrait;
use App\User\Domain\Factory\UserFactory;
use App\User\Domain\Security\UserRole;
use Doctrine\Bundle\DoctrineBundle\DataCollector\DoctrineDataCollector;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * After the projection changed, the public views of the overview, the closed department assignments and the transport
 * time profile are warmed in a message (#3205). Fixture: three hospitals with 20 projection rows each in May 2026, half
 * of them to a closed department; "now" is 15 June 2026. Three hospitals with equal shares let the public view pass the
 * comparison rule (#2529), so the pages calculate.
 *
 * A request that finds every result in the cache sends no query that counts projection rows.
 */
#[ResetDatabase]
final class PublicViewsCacheWarmingTest extends WebTestCase
{
    use ClockSensitiveTrait;
    use InsertsProjectionRowsTrait;

    private const string NOW = '2026-06-15 10:00:00';

    private KernelBrowser $client;

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        self::mockTime(new \DateTimeImmutable(self::NOW));
        $state = StateFactory::createOne();
        foreach (['Warm North', 'Warm South', 'Warm East'] as $name) {
            $area = DispatchAreaFactory::createOne(['name' => $name, 'state' => $state]);
            $hospital = HospitalFactory::createOne(['state' => $state, 'dispatchArea' => $area]);
            for ($day = 1; $day <= 20; ++$day) {
                $this->insertProjectionRow(sprintf('2026-05-%02d 10:00:00', $day), [
                    'hospital_id' => (int) $hospital->getId(),
                    'dispatch_area_id' => (int) $area->getId(),
                    'state_id' => (int) $state->getId(),
                    'department_was_closed' => 0 === $day % 2,
                ]);
            }
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function views(): iterable
    {
        yield 'overview' => ['/statistics/?scope=public&period=last_12_months'];
        yield 'overview top lists' => ['/statistics/overview/top-reports?scope=public&period=last_12_months'];
        yield 'overview self benchmark' => ['/statistics/overview/self-benchmark?scope=public&period=last_12_months'];
        yield 'overview capacity' => ['/statistics/overview/capacity?scope=public&period=last_12_months'];
        yield 'closed departments' => ['/statistics/closed-department-assignments?scope=public&period=all'];
        yield 'closed department details' => ['/statistics/closed-department-assignments/details?scope=public&period=all'];
        yield 'transport time profile' => ['/statistics/reports/transport_time_profile?scope=public&period=all'];
    }

    #[DataProvider('views')]
    public function testAViewCalculatesOnlyWithoutWarming(string $url): void
    {
        $cold = $this->calculationsOfAFreshRequest($url, static function (): void {
        });
        $warm = $this->calculationsOfAFreshRequest($url, static function (): void {
            self::getContainer()->get(MessageBusInterface::class)->dispatch(new WarmPublicViewsCache());
            self::assertSame(1, self::consumeQueuedMessages('async_priority_low'));
        });

        self::assertNotSame([], $cold);
        self::assertSame([], $warm);
    }

    public function testTheWarmerBuildsThreeViewsInTwoPeriods(): void
    {
        self::assertSame(6, self::getContainer()->get(PublicViewsCacheWarmer::class)->warm());
    }

    public function testARunForAnOlderProjectionVersionStopsAtOnce(): void
    {
        self::assertSame(0, self::getContainer()->get(PublicViewsCacheWarmer::class)->warm('an older version'));
    }

    /**
     * A fresh kernel (empty array cache), $prepare, then one request of a user without own hospitals.
     *
     * @return list<string> the statements that count projection rows
     */
    private function calculationsOfAFreshRequest(string $url, \Closure $prepare): array
    {
        self::ensureKernelShutdown();
        $this->client = self::createClient();
        self::mockTime(new \DateTimeImmutable(self::NOW));
        $this->client->loginUser(UserFactory::createOne(['roles' => [UserRole::USER], 'locale' => 'en']));
        $prepare();
        self::getContainer()->get('doctrine.debug_data_holder')->reset();
        $this->client->enableProfiler();

        $this->client->request(Request::METHOD_GET, $url);

        self::assertResponseIsSuccessful();
        $profile = $this->client->getProfile();
        self::assertNotFalse($profile);
        $collector = $profile->getCollector('db');
        self::assertInstanceOf(DoctrineDataCollector::class, $collector);
        $calculations = [];
        foreach ($collector->getQueries() as $queries) {
            foreach ($queries as $query) {
                $sql = (string) $query['sql'];
                if (str_contains($sql, 'allocation_stats_projection') && str_contains($sql, 'COUNT(')) {
                    $calculations[] = $sql;
                }
            }
        }

        return $calculations;
    }
}
