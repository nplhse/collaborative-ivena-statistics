<?php

declare(strict_types=1);

namespace App\Tests\Shared\Functional\Controller;

use App\Tests\Support\Translation\AssertsNoMissingTranslations;
use App\User\Domain\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * Entry point, access and topic wiring of the Tools index.
 *
 * Moved to lower levels:
 * - order of tools and groups, available topics, narrowing to a topic: Unit/Application/Navigation/Tool/ToolRegistryTest
 * - order of the header entries and the active entry: Integration/Navigation/PrimaryNavigationTest
 */
#[ResetDatabase]
final class ToolsIndexControllerTest extends WebTestCase
{
    use AssertsNoMissingTranslations;

    public function testGuestIsSentToLogin(): void
    {
        $client = self::createClient();

        $client->request(Request::METHOD_GET, '/tools');

        self::assertResponseRedirects('/login');
    }

    public function testParticipantSeesIndicationReviewAndActiveNavigationEntry(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]));

        $client->request(Request::METHOD_GET, '/tools');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="tools-card"][data-tool-key="indication_review"] [data-testid="tools-card-link"][href="/tools/indication-review"]');
        self::assertSelectorExists('#navbar-menu li.nav-item.active[data-testid="nav-tools"] a[href="/tools"]');
    }

    public function testTopicBadgesLinkToTheirFilter(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]));

        $crawler = $client->request(Request::METHOD_GET, '/tools');

        self::assertSame(
            ['/tools?topic=indications', '/tools?topic=allocations'],
            $crawler->filter('[data-tool-key="indication_review"] [data-testid="tools-card-topic"]')->each(static fn ($badge): string => (string) $badge->attr('href')),
        );
    }

    public function testATopicShowsOnlyItsTools(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_ADMIN']]));

        $client->request(Request::METHOD_GET, '/tools', ['topic' => 'imports']);

        self::assertResponseIsSuccessful();
        self::assertSame(
            ['encounter_data_prep'],
            $client->getCrawler()->filter('[data-testid="tools-card"]')->each(static fn ($card): string => (string) $card->attr('data-tool-key')),
        );
        self::assertSelectorExists('[data-testid="tools-topic-option"].active[data-tools-topic="imports"][aria-current="true"]');
    }

    public function testATopicWithoutVisibleToolsIsIgnored(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]));

        $client->request(Request::METHOD_GET, '/tools', ['topic' => 'encounters']);

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-tool-key="indication_review"]');
    }

    public function testUserWithoutToolsSeesEmptyStateAndNoNavigationEntry(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne(['roles' => ['ROLE_USER']]));

        $client->request(Request::METHOD_GET, '/tools');

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-testid="tools-card"]');
        self::assertSelectorNotExists('[data-testid="nav-tools"]');
        self::assertSelectorExists('[data-testid="tools-index"] .empty-action a[href="/"]');
    }

    public function testGermanPageHasNoMissingTranslations(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]));
        $client->enableProfiler();

        $client->request(Request::METHOD_GET, '/tools', server: ['HTTP_Accept-Language' => 'de-DE,de;q=0.9']);

        self::assertResponseIsSuccessful();
        $this->assertNoMissingTranslations($client->getProfile());
    }
}
