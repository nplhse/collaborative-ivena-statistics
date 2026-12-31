<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Functional\Controller;

use App\Statistics\Application\Contract\ClosureVolumeProjectionRebuildInterface;
use App\Statistics\Application\Message\WarmClosureVolumeBurdenCache;
use App\Tests\Statistics\Support\SeedsBurdenWarmingFixture;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use App\User\Domain\Security\UserRole;
use Doctrine\Bundle\DoctrineBundle\DataCollector\DoctrineDataCollector;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * After a closure volume rebuild, the default overview of the volume burden is warmed in a message (#1012). The fixture
 * is described in SeedsBurdenWarmingFixture; which entries the warmer fills is tested in ClosureVolumeBurdenWarmerTest.
 *
 * A frame request that hits the cache does not calculate: every calculation starts with the existence check
 * `ClosureVolumeProjectionQuery::hasRows()` (`… FROM closure_volume_population WHERE hospital_id IN …`), which the test counts.
 */
#[ResetDatabase]
final class ClosureVolumeBurdenWarmingTest extends WebTestCase
{
    use ClockSensitiveTrait;
    use SeedsBurdenWarmingFixture;

    private KernelBrowser $client;

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->followRedirects(true);
        $this->seedWarmingFixture();
    }

    public function testTheRebuildQueuesTheWarming(): void
    {
        $this->rebuild([$this->northId]);

        self::assertQueuedMessageCount(1, 'async_priority_low', WarmClosureVolumeBurdenCache::class);
        $message = self::getQueuedMessages('async_priority_low')[0]->getMessage();
        self::assertInstanceOf(WarmClosureVolumeBurdenCache::class, $message);
        self::assertNull($message->hospitalIds);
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

    /**
     * The rebuild of the south clears the whole cache, so the users of the north need their entries again as well (#3517).
     */
    public function testARebuildOfOneHospitalRewarmsTheOtherHospitalsToo(): void
    {
        $northFrame = $this->frameUrl($this->northOwner);
        $rebuildSouthAfterAll = function (): void {
            $this->rebuild();
            $this->warm();
            $this->rebuild([$this->southId]);
            $this->warm();
        };

        $northCalculations = $this->burdenCalculationsOfAFreshFrameRequest($this->northOwner, $northFrame, $rebuildSouthAfterAll);

        self::assertSame(0, $northCalculations);
    }

    /**
     * The overview of an administrator covers both hospitals (#3517). Another administrator than the one the warmer
     * takes (the first active one) gets the same entry.
     */
    public function testAfterWarmingTheDefaultFrameOfAnAdministratorIsACacheHit(): void
    {
        UserFactory::createOne(['roles' => [UserRole::USER, UserRole::ADMIN], 'locale' => 'en', 'isEnabled' => true, 'isVerified' => true]);
        $administrator = UserFactory::createOne(['roles' => [UserRole::USER, UserRole::ADMIN], 'locale' => 'en', 'isEnabled' => true, 'isVerified' => true]);
        $frame = $this->frameUrl($administrator);

        $calculations = $this->burdenCalculationsOfAFreshFrameRequest($administrator, $frame, function (): void {
            $this->rebuild();
            $this->warm();
        });

        self::assertSame(0, $calculations);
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
            'FROM closure_volume_population WHERE hospital_id IN',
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
}
