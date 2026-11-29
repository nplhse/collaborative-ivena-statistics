<?php

declare(strict_types=1);

namespace App\Tests\Shared\Functional\Controller;

use App\Content\Domain\Entity\Page;
use App\Content\Domain\Entity\PageTranslation;
use App\Content\Infrastructure\Factory\PageFactory;
use App\User\Domain\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Entry point and access wiring of the HTML sitemap.
 *
 * Moved to lower levels:
 * - sections per role, footer columns, which content pages are listed:
 *   Integration/Navigation/SitemapProviderTest and Unit/Application/Navigation/SitemapProviderTest
 * - labels and translations: `make lint-trans`
 */
#[ResetDatabase]
final class SitemapControllerTest extends WebTestCase
{
    use Factories;

    public function testGuestCanViewPublicSitemapPageLinkedFromTheFooter(): void
    {
        $client = self::createClient();

        $client->request(Request::METHOD_GET, '/sitemap');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('.sitemap__links a.sitemap-tile--link[data-testid="sitemap-section-blog"][href="/blog"]');
        self::assertSelectorNotExists('[data-testid="sitemap-section-explore"]');
        self::assertSelectorExists('footer a[href="/sitemap"]');
    }

    public function testParticipantSeesExploreSectionOnSitemap(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]));

        $client->request(Request::METHOD_GET, '/sitemap');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('.sitemap__main [data-testid="sitemap-section-explore"]');
    }

    public function testChildPagesAreRenderedAsANestedList(): void
    {
        $client = self::createClient();
        $this->seedContentPages();

        $client->request(Request::METHOD_GET, '/sitemap');

        self::assertSelectorTextContains('[data-testid="sitemap-section-pages"] .sitemap-tile__list--nested', 'Child page');
    }

    private function seedContentPages(): void
    {
        $guidesParent = PageFactory::createOne([
            'title' => 'Guides',
            'slug' => 'guides',
            'path' => '/guides',
            'key' => null,
            'status' => PageTranslation::STATUS_PUBLISHED,
            'visibility' => Page::VISIBILITY_PUBLIC,
            'sortOrder' => 1,
        ]);

        PageFactory::createOne([
            'title' => 'Custom guide',
            'slug' => 'custom-guide',
            'path' => '/guides/custom-guide',
            'parent' => $guidesParent,
            'key' => null,
            'status' => PageTranslation::STATUS_PUBLISHED,
            'visibility' => Page::VISIBILITY_PUBLIC,
            'sortOrder' => 1,
        ]);

        PageFactory::createOne([
            'title' => 'Child page',
            'slug' => 'child-page',
            'path' => '/guides/child-page',
            'parent' => $guidesParent,
            'key' => null,
            'status' => PageTranslation::STATUS_PUBLISHED,
            'visibility' => Page::VISIBILITY_PUBLIC,
            'sortOrder' => 2,
        ]);

        PageFactory::createOne([
            'title' => 'Members only',
            'slug' => 'members-only',
            'path' => '/members-only',
            'key' => null,
            'status' => PageTranslation::STATUS_PUBLISHED,
            'visibility' => Page::VISIBILITY_AUTHENTICATED,
        ]);
    }
}
