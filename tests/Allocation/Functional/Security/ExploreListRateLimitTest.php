<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Functional\Security;

use App\User\Domain\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Smoke: Explore GETs stay reachable under the generous when@test explore_list limit.
 * Enforcement is covered by ExploreListRateLimitSubscriberTest (unit).
 */
#[ResetDatabase]
final class ExploreListRateLimitTest extends WebTestCase
{
    use Factories;

    public function testAnExploreListStaysReachableForAParticipant(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]));
        $client->getContainer()->get('cache.rate_limiter')->clear();

        $client->request(Request::METHOD_GET, '/explore/indication');

        self::assertResponseIsSuccessful();
    }
}
