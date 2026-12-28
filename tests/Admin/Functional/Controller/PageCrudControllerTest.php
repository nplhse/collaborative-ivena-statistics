<?php

declare(strict_types=1);

namespace App\Tests\Admin\Functional\Controller;

use App\Content\Domain\Entity\Page;
use App\Content\Domain\Entity\PageTranslation;
use App\Content\Infrastructure\Factory\PageFactory;
use App\Content\Infrastructure\Factory\PageTranslationFactory;
use App\Shared\Application\Locale\SupportedLocales;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class PageCrudControllerTest extends WebTestCase
{
    public function testAdminCanOpenThePageIndex(): void
    {
        $client = self::createClient();
        $client->loginUser($this->createAdmin());

        $client->request(Request::METHOD_GET, '/admin/page');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Pages');
    }

    public function testAdminCanOpenTheNewPageForm(): void
    {
        $client = self::createClient();
        $client->loginUser($this->createAdmin());

        $crawler = $client->request(Request::METHOD_GET, '/admin/page/new');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Create Page');
        self::assertSame(['Public', 'Signed-in users'], $crawler->filter('select[name="Page[visibility]"] option[value!=""]')->extract(['_text']));
    }

    public function testNonAdminUserGetsForbiddenOnPageIndex(): void
    {
        $client = self::createClient();

        $user = UserFactory::createOne(['username' => 'page-regular']);

        $client->loginUser($user);
        $client->request(Request::METHOD_GET, '/admin/page');

        self::assertResponseStatusCodeSame(403);
    }

    public function testAddTranslationLinkOnThePageDetailCarriesThePageNotItsEntityId(): void
    {
        $client = self::createClient();

        // English exists via factory; German is missing → "New" link for de must not reuse the Page entityId.
        $page = PageFactory::createOne([
            'title' => 'About us',
            'slug' => 'about-us-admin',
            'path' => '/about-us-admin',
            'status' => PageTranslation::STATUS_PUBLISHED,
        ]);
        $client->loginUser($this->createAdmin());

        $crawler = $client->request(Request::METHOD_GET, sprintf('/admin/page/%d', $page->getId()));

        self::assertResponseIsSuccessful();
        // The row button showed EasyAdmin's "Add %entity_label_singular%" with the placeholder unresolved.
        self::assertSame('Add translation', trim($crawler->filter('table a.btn-success')->text()));
        $href = (string) $crawler->filter('a[href*="/page-translation/new"]')->first()->attr('href');
        self::assertStringNotContainsString('/page-translation/'.(string) $page->getId(), $href);
        self::assertDoesNotMatchRegularExpression('#entityId='.(string) $page->getId().'(?:&|$)#', $href);
        self::assertMatchesRegularExpression('#(?:\?|&)pageId='.(string) $page->getId().'(?:&|$)#', $href);
    }

    public function testTheNewTranslationFormOpensForAPage(): void
    {
        $client = self::createClient();
        $page = PageFactory::createOne([
            'title' => 'About us',
            'slug' => 'about-us-admin',
            'path' => '/about-us-admin',
            'status' => PageTranslation::STATUS_PUBLISHED,
        ]);
        $client->loginUser($this->createAdmin());

        $client->request(Request::METHOD_GET, sprintf('/admin/page-translation/new?pageId=%d&locale=de', $page->getId()));

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Create');
    }

    public function testPageDetailShowsPublicLinksForPublishedTranslations(): void
    {
        $client = self::createClient();
        $admin = $this->createAdmin();

        $page = PageFactory::new()->withoutDefaultTranslation()->create([
            'title' => 'Multilingual',
            'slug' => 'multilingual-root',
            'path' => '/multilingual-root-legacy',
            'status' => PageTranslation::STATUS_PUBLISHED,
        ]);

        PageTranslationFactory::createOne([
            'page' => $page,
            'locale' => SupportedLocales::DEFAULT,
            'title' => 'About EN',
            'slug' => 'about-en-admin',
            'path' => '/about-en-admin',
            'status' => PageTranslation::STATUS_PUBLISHED,
        ]);

        PageTranslationFactory::createOne([
            'page' => $page,
            'locale' => SupportedLocales::GERMAN,
            'title' => 'Über uns DE',
            'slug' => 'ueber-uns-de-admin',
            'path' => '/ueber-uns-de-admin',
            'status' => PageTranslation::STATUS_PUBLISHED,
        ]);

        $client->loginUser($admin);
        $crawler = $client->request(Request::METHOD_GET, sprintf('/admin/page/%d', $page->getId()));
        self::assertResponseIsSuccessful();

        $publicLinks = $crawler->filter('a[href="/about-en-admin"], a[href="/ueber-uns-de-admin"]');
        self::assertCount(2, $publicLinks);
        self::assertStringContainsString('About EN', $crawler->filter('body')->text());
        self::assertStringContainsString('Über uns DE', $crawler->filter('body')->text());
    }

    public function testTranslationsPanelShowsTheStatusInTheAdminLanguage(): void
    {
        $client = self::createClient();
        $page = PageFactory::new()->withoutDefaultTranslation()->create([
            'title' => 'Status panel',
            'slug' => 'status-panel-root',
            'path' => '/status-panel-root',
            'status' => PageTranslation::STATUS_PUBLISHED,
        ]);
        PageTranslationFactory::createOne([
            'page' => $page,
            'locale' => SupportedLocales::DEFAULT,
            'title' => 'Status EN',
            'slug' => 'status-en',
            'path' => '/status-en',
            'status' => PageTranslation::STATUS_PUBLISHED,
        ]);
        PageTranslationFactory::createOne([
            'page' => $page,
            'locale' => SupportedLocales::GERMAN,
            'title' => 'Status DE',
            'slug' => 'status-de',
            'path' => '/status-de',
            'status' => PageTranslation::STATUS_DRAFT,
        ]);

        $client->loginUser(UserFactory::new()->asAdmin()->create(['locale' => 'de']));
        $crawler = $client->request(Request::METHOD_GET, sprintf('/admin/page/%d', $page->getId()));
        self::assertResponseIsSuccessful();

        // One row per locale (en, de): the status badge was hard-coded English before.
        self::assertSame(
            ['Veröffentlicht', 'Entwurf'],
            $crawler->filter('table tbody tr td:nth-child(2) .badge')->each(static fn ($badge): string => trim($badge->text())),
        );
    }

    public function testTranslationDetailShowsRelatedPageAndSiblingLinks(): void
    {
        $client = self::createClient();
        $admin = $this->createAdmin();

        $page = PageFactory::new()->withoutDefaultTranslation()->create([
            'title' => 'Relations Page',
            'slug' => 'relations-page',
            'path' => '/relations-page-legacy',
        ]);

        $en = PageTranslationFactory::createOne([
            'page' => $page,
            'locale' => SupportedLocales::DEFAULT,
            'title' => 'Relations EN',
            'slug' => 'relations-en',
            'path' => '/relations-en',
            'status' => PageTranslation::STATUS_PUBLISHED,
        ]);

        PageTranslationFactory::createOne([
            'page' => $page,
            'locale' => SupportedLocales::GERMAN,
            'title' => 'Relations DE',
            'slug' => 'relations-de',
            'path' => '/relations-de',
            'status' => PageTranslation::STATUS_DRAFT,
        ]);

        $client->loginUser($admin);
        $crawler = $client->request(Request::METHOD_GET, sprintf('/admin/page-translation/%d', $en->getId()));
        self::assertResponseIsSuccessful();

        $body = $crawler->filter('body')->text();
        self::assertStringContainsString('Relations DE', $body);
        self::assertStringContainsString((string) $page->getId(), $body);

        $pageDetailLinks = $crawler->filter(sprintf('a[href*="/admin/page/%d"]', $page->getId()));
        self::assertGreaterThan(0, $pageDetailLinks->count());
    }

    public function testPageIndexOmitsTimestampColumns(): void
    {
        $client = self::createClient();
        $admin = $this->createAdmin();
        PageFactory::createOne([
            'title' => 'Index Page',
            'slug' => 'index-page-admin',
            'path' => '/index-page-admin',
            'status' => PageTranslation::STATUS_DRAFT,
        ]);

        $client->loginUser($admin);
        $crawler = $client->request(Request::METHOD_GET, '/admin/page');
        self::assertResponseIsSuccessful();

        $headerText = implode(' | ', $crawler->filter('table thead th')->each(static fn ($node): string => trim($node->text())));
        self::assertStringNotContainsString('Created', $headerText);
        self::assertStringNotContainsString('Updated', $headerText);
    }

    public function testPageTranslationIndexOmitsSecondaryColumns(): void
    {
        $client = self::createClient();
        $this->createBlocksPage();
        $client->loginUser($this->createAdmin());

        $crawler = $client->request(Request::METHOD_GET, '/admin/page-translation');

        self::assertResponseIsSuccessful();
        $headerText = implode(' | ', $crawler->filter('table thead th')->each(static fn ($node): string => trim($node->text())));
        self::assertStringContainsString('Title', $headerText);
        self::assertStringNotContainsString('Show table of contents', $headerText);
        self::assertStringNotContainsString('Created', $headerText);
    }

    public function testPageTranslationDetailSummarizesTheBlocksWithoutFormFields(): void
    {
        $client = self::createClient();
        $translation = $this->createBlocksPage()->translation('en');
        self::assertInstanceOf(PageTranslation::class, $translation);
        $client->loginUser($this->createAdmin());

        $crawler = $client->request(Request::METHOD_GET, sprintf('/admin/page-translation/%d', $translation->getId()));

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Headline', $crawler->text());
        self::assertCount(0, $crawler->filter('[name^="PageTranslation[content]"]'));
    }

    private function createBlocksPage(): Page
    {
        return PageFactory::createOne([
            'title' => 'Blocks Page',
            'slug' => 'blocks-page-admin',
            'path' => '/blocks-page-admin',
            'status' => PageTranslation::STATUS_DRAFT,
            'content' => [
                [
                    'type' => 'headline',
                    'enabled' => true,
                    'data' => ['text' => 'Headline block', 'level' => 'h2'],
                ],
            ],
        ]);
    }

    private function createAdmin(): User
    {
        return UserFactory::new()->asAdmin()->create(['username' => 'page-admin']);
    }
}
