<?php

declare(strict_types=1);

namespace App\Tests\Content\Functional\Controller;

use App\Content\Domain\Entity\PageTranslation;
use App\Content\Domain\Enum\PageKey;
use App\Content\Infrastructure\Factory\PageFactory;
use App\User\Domain\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * Who sees the editorial homepage (#433) at which address. Its rules are covered by PageValidationTest.
 */
#[ResetDatabase]
final class HomepageTest extends WebTestCase
{
    public function testGuestsSeeTheHomepageAtTheRoot(): void
    {
        $client = self::createClient();
        $this->createHomepage();

        $client->request(Request::METHOD_GET, '/');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-testid="homepage"]', 'Welcome from the database');
        self::assertSelectorNotExists('[data-testid="page-edit-action"]');
    }

    public function testADraftHomepageIsNotShown(): void
    {
        $client = self::createClient();
        $this->createHomepage(PageTranslation::STATUS_DRAFT);

        $client->request(Request::METHOD_GET, '/');

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-testid="homepage"]');
    }

    public function testTheOwnPathDoesNotExistForGuests(): void
    {
        $client = self::createClient();
        $this->createHomepage();

        $client->request(Request::METHOD_GET, '/welcome');

        self::assertResponseStatusCodeSame(404);
    }

    public function testAdministratorsSeeTheDashboardAtTheRootAndTheHomepageAtItsOwnPath(): void
    {
        $client = self::createClient();
        $this->createHomepage();
        $client->loginUser(UserFactory::new()->asAdmin()->create());

        $client->request(Request::METHOD_GET, '/');
        self::assertSelectorExists('[data-testid="dashboard-metrics"]');

        $client->request(Request::METHOD_GET, '/welcome');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-testid="homepage"]', 'Welcome from the database');
        self::assertSelectorExists('[data-testid="page-edit-action"]');
    }

    private function createHomepage(string $status = PageTranslation::STATUS_PUBLISHED): void
    {
        PageFactory::createOne([
            'title' => 'Welcome',
            'slug' => 'welcome',
            'key' => PageKey::Home,
            'status' => $status,
            'content' => [['type' => 'richtext', 'data' => ['html' => '<p>Welcome from the database</p>']]],
        ]);
    }
}
