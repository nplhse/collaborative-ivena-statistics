<?php

declare(strict_types=1);

namespace App\Tests\Content\Functional\Controller;

use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Content\Domain\Entity\Page;
use App\Content\Domain\Entity\PageTranslation;
use App\Content\Infrastructure\Factory\PageFactory;
use App\Content\Infrastructure\Factory\PageTranslationFactory;
use App\Shared\Application\Locale\SupportedLocales;
use App\User\Domain\Factory\UserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * Page views: path resolution, access, language redirects and how the blocks reach the page. Which pages a viewer
 * may open is covered by PageAccessCheckerTest, the navigation by PageNavigationTreeProviderTest and
 * PageNavigationComponentTest, the outline by PageTableOfContentsBuilderTest, image sizes by PageImageBlockPresenterTest.
 */
#[ResetDatabase]
final class PageControllerTest extends WebTestCase
{
    public function testPublishedPublicPageIsResolvedByPath(): void
    {
        $client = self::createClient();

        $parent = PageFactory::createOne([
            'title' => 'Produkte',
            'slug' => 'produkte',
            'status' => PageTranslation::STATUS_PUBLISHED,
            'visibility' => Page::VISIBILITY_PUBLIC,
            'content' => [['type' => 'richtext', 'data' => ['html' => '<p>Produkte</p>']]],
        ]);

        PageFactory::createOne([
            'title' => 'Hosting',
            'slug' => 'hosting',
            'parent' => $parent,
            'status' => PageTranslation::STATUS_PUBLISHED,
            'visibility' => Page::VISIBILITY_PUBLIC,
            'content' => [['type' => 'richtext', 'data' => ['html' => '<p>Hosting</p>']]],
        ]);

        $client->request(Request::METHOD_GET, '/produkte/hosting');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Hosting');
        self::assertSelectorExists('nav[aria-label="breadcrumb"]');
        self::assertSelectorTextContains('nav[aria-label="breadcrumb"]', 'Produkte');
    }

    public function testDraftPageIsNotPubliclyVisible(): void
    {
        $client = self::createClient();

        PageFactory::createOne([
            'title' => 'Intern',
            'slug' => 'intern',
            'status' => PageTranslation::STATUS_DRAFT,
            'visibility' => Page::VISIBILITY_PUBLIC,
        ]);

        $client->request(Request::METHOD_GET, '/intern');
        self::assertResponseStatusCodeSame(404);
    }

    public function testAGuestIsSentToTheLoginForAMembersPage(): void
    {
        $client = self::createClient();
        $this->createMembersPage();

        $client->request(Request::METHOD_GET, '/mitgliederbereich');

        self::assertResponseRedirects('/login');
    }

    public function testASignedInUserSeesAMembersPage(): void
    {
        $client = self::createClient();
        $this->createMembersPage();
        $client->loginUser(UserFactory::createOne());

        $client->request(Request::METHOD_GET, '/mitgliederbereich');

        self::assertResponseIsSuccessful();
    }

    public function testPageRendersNewBlockTypesInSharedCard(): void
    {
        $client = self::createClient();

        PageFactory::createOne([
            'title' => 'Demo Blocks',
            'slug' => 'demo-blocks',
            'status' => PageTranslation::STATUS_PUBLISHED,
            'visibility' => Page::VISIBILITY_PUBLIC,
            'content' => [
                [
                    'type' => 'headline',
                    'data' => [
                        'text' => 'Demo Headline',
                        'level' => 'h2',
                    ],
                ],
                [
                    'type' => 'highlight',
                    'data' => [
                        'variant' => 'warning',
                        'title' => 'Important',
                        'html' => '<p>Warning content</p>',
                    ],
                ],
                [
                    'type' => 'image',
                    'data' => [
                        'src' => '/uploads/demo.jpg',
                        'alt' => 'Demo',
                        'size' => 'md',
                        'float' => 'left',
                    ],
                ],
                [
                    'type' => 'richtext',
                    'data' => ['html' => '<p>Wrapped text</p>'],
                ],
                [
                    'type' => 'accordion',
                    'data' => [
                        'items' => [
                            [
                                'title' => 'FAQ question',
                                'html' => '<p>FAQ answer</p>',
                                'openByDefault' => false,
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $client->request(Request::METHOD_GET, '/demo-blocks');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('article.card .page-content-blocks');
        self::assertSelectorTextContains('h2.page-content-headline', 'Demo Headline');
        self::assertSelectorExists('.page-content-highlight.alert-warning');
        self::assertSelectorExists('.page-content-image--size-md');
        self::assertSelectorExists('.page-content-image--float-left');
        self::assertSelectorExists('.page-content-accordion .accordion-button');
    }

    public function testBlockTitlesFollowTheHeadingAboveThem(): void
    {
        $client = self::createClient();
        $cards = static fn (string $title): array => ['type' => 'cards', 'data' => ['items' => [['title' => $title, 'html' => '<p>Text</p>']]]];

        PageFactory::createOne([
            'title' => 'Block levels',
            'slug' => 'block-levels',
            'status' => PageTranslation::STATUS_PUBLISHED,
            'visibility' => Page::VISIBILITY_PUBLIC,
            'content' => [
                $cards('Below the page title'),
                ['type' => 'richtext', 'data' => ['html' => '<p>Text without a heading</p>']],
                $cards('Still below the page title'),
                ['type' => 'headline', 'data' => ['text' => 'Section', 'level' => 'h2']],
                $cards('In the section'),
            ],
        ]);

        $crawler = $client->request(Request::METHOD_GET, '/block-levels');

        self::assertResponseIsSuccessful();
        self::assertSame(
            ['h2 Below the page title', 'h2 Still below the page title', 'h2 Section', 'h3 In the section'],
            $crawler->filter('.page-content-blocks')->filter('h2, h3')->each(static fn (Crawler $node): string => $node->nodeName().' '.trim($node->text())),
        );
    }

    public function testCardBlockAndNumberedSubpagesBlock(): void
    {
        $client = self::createClient();

        $guide = PageFactory::createOne([
            'title' => 'Guide',
            'slug' => 'guide',
            'status' => PageTranslation::STATUS_PUBLISHED,
            'visibility' => Page::VISIBILITY_PUBLIC,
            'content' => [
                ['type' => 'cards', 'data' => ['items' => [
                    ['icon' => 'tabler:user', 'title' => 'Hospital staff', 'html' => '<p>Start with your account.</p>', 'linkUrl' => '/guide/account', 'linkLabel' => 'Create an account'],
                    ['title' => 'Researchers', 'html' => '<p>Read about the data.</p>', 'linkUrl' => '/guide/data'],
                    ['title' => 'Everyone', 'html' => '<p>No link here.</p>'],
                ]]],
                ['type' => 'child_pages', 'data' => ['numbered' => true]],
            ],
        ]);
        PageFactory::createOne(['title' => 'Account', 'slug' => 'account', 'path' => '/guide/account', 'parent' => $guide, 'sortOrder' => 0, 'status' => PageTranslation::STATUS_PUBLISHED, 'summary' => 'Register first.']);
        PageFactory::createOne(['title' => 'Data', 'slug' => 'data', 'path' => '/guide/data', 'parent' => $guide, 'sortOrder' => 1, 'status' => PageTranslation::STATUS_PUBLISHED]);
        PageFactory::createOne(['title' => 'Members', 'slug' => 'members', 'path' => '/guide/members', 'parent' => $guide, 'sortOrder' => 2, 'status' => PageTranslation::STATUS_PUBLISHED, 'visibility' => Page::VISIBILITY_AUTHENTICATED]);

        $crawler = $client->request(Request::METHOD_GET, '/guide');

        self::assertResponseIsSuccessful();
        $cards = $crawler->filter('[data-testid="page-content-card"]');
        self::assertSame(['Hospital staff', 'Researchers', 'Everyone'], $cards->filter('.card-title')->each(static fn (Crawler $title): string => trim($title->text())));
        self::assertCount(1, $cards->first()->filter('.avatar svg'), 'icon');
        self::assertSame(['Create an account →', 'Read more →'], $cards->filter('a')->each(static fn (Crawler $link): string => trim($link->text())));
        self::assertCount(3, $crawler->filter('[data-testid="page-content-cards"] .col-md-4'));

        $children = $crawler->filter('[data-testid="page-child-card"]');
        self::assertSame(['Account', 'Data'], $children->filter('.card-title')->each(static fn (Crawler $title): string => trim($title->text())), 'pages for signed-in users stay hidden');
        self::assertSame(['Step 1', 'Step 2'], $children->filter('.badge')->each(static fn (Crawler $badge): string => trim($badge->text())));
        self::assertStringContainsString('Register first.', $children->first()->text());
    }

    public function testPluginsBlockLinksTheRepositoryAndShowsTheCommandOnlyForAPackage(): void
    {
        $client = self::createClient();
        PageFactory::createOne([
            'title' => 'Plugins',
            'slug' => 'plugins',
            'status' => PageTranslation::STATUS_PUBLISHED,
            'visibility' => Page::VISIBILITY_PUBLIC,
            'content' => [['type' => 'plugins', 'data' => ['items' => [
                ['title' => 'ED Visits', 'text' => 'Links <b>visits</b>.', 'linkUrl' => 'https://github.com/nplhse/cois-ed-visit', 'package' => 'nplhse/cois-ed-visit', 'topics' => 'ivena, mts', 'license' => 'MIT', 'release' => 'v0.1.0', 'releasedAt' => '2026-12-31', 'fetchedAt' => '2027-01-02'],
                ['title' => 'Draft', 'text' => 'Not published yet.', 'linkUrl' => 'https://example.org/draft', 'icon' => 'tabler:user'],
            ]]]],
        ]);

        $crawler = $client->request(Request::METHOD_GET, '/plugins');

        self::assertResponseIsSuccessful();
        $plugins = $crawler->filter('[data-testid="page-plugin"]');
        self::assertCount(2, $plugins);
        self::assertSame('https://github.com/nplhse/cois-ed-visit', $plugins->eq(0)->filter('a')->attr('href'));
        self::assertSame('composer require nplhse/cois-ed-visit', $plugins->eq(0)->filter('code')->text());
        self::assertStringContainsString('Links <b>visits</b>.', $plugins->eq(0)->text(), 'the description is plain text');
        self::assertSame(
            ['Installation composer require nplhse/cois-ed-visit', 'Topics ivena, mts', 'Release v0.1.0 (Dec 31, 2026)', 'License MIT'],
            $plugins->eq(0)->filter('.datagrid-item')->each(static fn (Crawler $fact): string => $fact->text()),
        );
        self::assertStringContainsString('From GitHub, as of Jan 2, 2027', $plugins->eq(0)->text());
        self::assertSame('View on GitHub', $plugins->eq(0)->filter('a')->text());
        self::assertCount(0, $plugins->eq(1)->filter('.datagrid'));
        self::assertSame('View repository', $plugins->eq(1)->filter('a')->text());
    }

    public function testBoardMembersBlockShowsGuestsDisplayNamesOnly(): void
    {
        $client = self::createClient();
        $this->createBoardMembersPage();

        $crawler = $client->request(Request::METHOD_GET, '/about-us');

        self::assertResponseIsSuccessful();
        // Sorted by display name (Bert, carla, Erika). Anonymous visitors see display names, a neutral label
        // without one, and no usernames, links or hospitals (#1711).
        self::assertSame(['Bert Beispiel', 'Board member', 'Erika Muster'], $this->boardMemberNames($crawler));
        self::assertCount(0, $crawler->filter('[data-testid="board-member"] a'));
        self::assertCount(0, $crawler->filter('[data-testid="board-member-hospitals"]'));
        self::assertSame(['BB', 'EM'], $crawler->filter('[data-testid="board-member"] [data-avatar="initials"]')->each(static fn (Crawler $a): string => trim($a->text())));
        $blockHtml = $crawler->filter('[data-testid="board-members"]')->outerHtml();
        foreach (['erika', 'bert', 'carla'] as $username) {
            self::assertStringNotContainsString($username, $blockHtml);
        }
    }

    public function testBoardMembersBlockShowsNoUsernamesToSignedInUsersWithoutParticipation(): void
    {
        $client = self::createClient();
        $this->createBoardMembersPage();
        $client->loginUser(UserFactory::createOne());

        $crawler = $client->request(Request::METHOD_GET, '/about-us');

        self::assertSame(['Bert Beispiel', 'Board member', 'Erika Muster'], $this->boardMemberNames($crawler));
    }

    public function testBoardMembersBlockShowsParticipantsUsernamesProfilesAndHospitals(): void
    {
        $client = self::createClient();
        $this->createBoardMembersPage();
        $client->loginUser(UserFactory::new()->asParticipant()->create());

        $crawler = $client->request(Request::METHOD_GET, '/about-us');

        self::assertSame(['Bert Beispiel', 'carla', 'Erika Muster'], $this->boardMemberNames($crawler));
        self::assertSame('/explore/user/bert', $crawler->filter('[data-testid="board-member"] a')->first()->attr('href'));
        self::assertSame(['Klinikum Nord; Klinikum Süd'], $crawler->filter('[data-testid="board-member-hospitals"]')->each(static fn (Crawler $h): string => trim($h->text())));
    }

    public function testSidebarNavigationMarksTheCurrentPage(): void
    {
        $client = self::createClient();
        $handbook = PageFactory::createOne(['title' => 'Handbook', 'slug' => 'handbook', 'status' => PageTranslation::STATUS_PUBLISHED]);
        PageFactory::createOne([
            'title' => 'Section',
            'slug' => 'section',
            'parent' => $handbook,
            'status' => PageTranslation::STATUS_PUBLISHED,
            'content' => [['type' => 'richtext', 'data' => ['html' => '<p>Section</p>']]],
        ]);

        $crawler = $client->request(Request::METHOD_GET, '/handbook/section');

        self::assertResponseIsSuccessful();
        $navigation = $crawler->filter('[data-testid="page-sidebar"] [data-testid="page-navigation"]');
        self::assertCount(1, $navigation);
        self::assertSame('Section', $navigation->filter('[aria-current="page"]')->text());
    }

    public function testPublishedLanguageAlternatesAreLinkedAndLocaleSwitchRedirectsToSiblingPath(): void
    {
        $client = self::createClient();

        $page = PageFactory::new()->withoutDefaultTranslation()->create([
            'title' => 'About',
            'slug' => 'about-root',
            'path' => '/about-root-legacy',
            'status' => PageTranslation::STATUS_PUBLISHED,
            'visibility' => Page::VISIBILITY_PUBLIC,
        ]);

        PageTranslationFactory::createOne([
            'page' => $page,
            'locale' => SupportedLocales::DEFAULT,
            'title' => 'About us',
            'slug' => 'about-us',
            'path' => '/about-us',
            'status' => PageTranslation::STATUS_PUBLISHED,
            'content' => [['type' => 'richtext', 'enabled' => true, 'data' => ['html' => '<p>About EN</p>']]],
        ]);

        PageTranslationFactory::createOne([
            'page' => $page,
            'locale' => SupportedLocales::GERMAN,
            'title' => 'Über uns',
            'slug' => 'ueber-uns',
            'path' => '/ueber-uns',
            'status' => PageTranslation::STATUS_PUBLISHED,
            'content' => [['type' => 'richtext', 'enabled' => true, 'data' => ['html' => '<p>About DE</p>']]],
        ]);

        $crawler = $client->request(Request::METHOD_GET, '/about-us');
        self::assertResponseIsSuccessful();

        $deLink = $crawler->filter('a.dropdown-item[href*="/locale/switch/de"]')->link();
        self::assertStringContainsString('_target_path=/ueber-uns', $deLink->getUri());

        $client->click($deLink);

        self::assertResponseRedirects('/ueber-uns');
        $client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1.fw-bold', 'Über uns');
        self::assertSelectorTextContains('.page-content-blocks', 'About DE');
    }

    public function testPathOfOtherLocaleRedirectsToPublishedSiblingInRequestLocale(): void
    {
        $client = self::createClient();
        $this->createBilingualPage();

        $client->request(Request::METHOD_GET, '/guide-en', server: ['HTTP_ACCEPT_LANGUAGE' => 'de-DE,de;q=0.9']);

        self::assertResponseStatusCodeSame(302);
        self::assertResponseRedirects('/handbuch-de');

        $client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1.fw-bold', 'Handbuch');
        self::assertSelectorTextContains('.page-content-blocks', 'Guide DE');
    }

    public function testRedirectToSiblingPreservesQueryString(): void
    {
        $client = self::createClient();
        $this->createBilingualPage();

        $client->request(Request::METHOD_GET, '/guide-en?a=1&b=two', server: ['HTTP_ACCEPT_LANGUAGE' => 'de']);

        self::assertResponseRedirects('/handbuch-de?a=1&b=two', 302);
    }

    public function testPathMatchingRequestLocaleIsShownWithoutRedirect(): void
    {
        $client = self::createClient();
        $this->createBilingualPage();

        $client->request(Request::METHOD_GET, '/handbuch-de', server: ['HTTP_ACCEPT_LANGUAGE' => 'de']);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1.fw-bold', 'Handbuch');
        self::assertSelectorTextContains('.page-content-blocks', 'Guide DE');
    }

    public function testPathOfOtherLocaleIsShownWhenNoSiblingIsPublishedInRequestLocale(): void
    {
        $client = self::createClient();
        $this->createBilingualPage(germanStatus: PageTranslation::STATUS_DRAFT);

        $client->request(Request::METHOD_GET, '/guide-en', server: ['HTTP_ACCEPT_LANGUAGE' => 'de']);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1.fw-bold', 'Guide');
        self::assertSelectorTextContains('.page-content-blocks', 'Guide EN');
    }

    public function testTableOfContentsIsRenderedWhenEnabledAndHeadingsExist(): void
    {
        $client = self::createClient();

        $page = PageFactory::new()->withoutDefaultTranslation()->create([
            'title' => 'Guide',
            'slug' => 'guide',
            'path' => '/guide',
            'status' => PageTranslation::STATUS_PUBLISHED,
            'visibility' => Page::VISIBILITY_PUBLIC,
        ]);

        PageTranslationFactory::createOne([
            'page' => $page,
            'locale' => SupportedLocales::DEFAULT,
            'title' => 'Guide',
            'slug' => 'guide',
            'path' => '/guide',
            'status' => PageTranslation::STATUS_PUBLISHED,
            'showToc' => true,
            'content' => [
                [
                    'type' => 'headline',
                    'enabled' => true,
                    'data' => ['text' => 'Getting started', 'level' => 'h2'],
                ],
                [
                    'type' => 'richtext',
                    'enabled' => true,
                    'data' => ['html' => '<h3>First steps</h3><p>Hello</p>'],
                ],
            ],
        ]);

        $client->request(Request::METHOD_GET, '/guide');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="page-toc"]');
        self::assertSelectorExists('[data-testid="page-toc"] a[href="#getting-started"]');
        self::assertSelectorExists('[data-testid="page-toc"] a[href="#first-steps"]');
        self::assertSelectorExists('[data-testid="page-toc"] .page-nav-row:not(.page-nav-row--sub) a[href="#getting-started"]', 'the top heading level is a main row');
        self::assertSelectorExists('[data-testid="page-toc"] .page-nav-row--sub[style*="--page-nav-depth: 1"] a[href="#first-steps"]', 'deeper headings are indented sub-rows');
        self::assertSelectorExists('h2#getting-started.page-content-headline');
        self::assertSelectorExists('h3#first-steps');
    }

    public function testAStoredH1InTheContentBecomesAnH2OfTheSameSize(): void
    {
        $client = self::createClient();
        PageFactory::createOne([
            'title' => 'Legal notice',
            'slug' => 'legal-notice',
            'path' => '/legal-notice',
            'status' => PageTranslation::STATUS_PUBLISHED,
            'content' => [
                ['type' => 'headline', 'enabled' => true, 'data' => ['text' => 'Provider', 'level' => 'h1']],
                ['type' => 'richtext', 'enabled' => true, 'data' => ['html' => '<h1>Contact</h1><p>Text</p>']],
                ['type' => 'highlight', 'enabled' => true, 'data' => ['html' => '<h1>Note</h1><p>Text</p>', 'variant' => 'info']],
            ],
        ]);

        $crawler = $client->request(Request::METHOD_GET, '/legal-notice');

        self::assertResponseIsSuccessful();
        self::assertSame(['Legal notice'], $crawler->filter('h1')->each(static fn (Crawler $node): string => $node->text()));
        self::assertSame(['Provider', 'Contact', 'Note'], $crawler->filter('h2.h1')->each(static fn (Crawler $node): string => $node->text()));
    }

    #[DataProvider('viewersWithoutEditShortcut')]
    public function testOnlyAdminsSeeTheEditShortcut(bool $signedIn): void
    {
        $client = self::createClient();
        $this->createEditablePage();
        if ($signedIn) {
            $client->loginUser(UserFactory::createOne());
        }

        $client->request(Request::METHOD_GET, '/editable-page');

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-testid="page-edit-action"]');
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function viewersWithoutEditShortcut(): iterable
    {
        yield 'guest' => [false];
        yield 'user' => [true];
    }

    public function testAdminSeesEditShortcutToTranslationBackend(): void
    {
        $client = self::createClient();
        $translation = $this->createEditablePage();
        $client->loginUser(UserFactory::new()->asAdmin()->create());

        $client->request(Request::METHOD_GET, '/editable-page');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists(sprintf(
            '[data-testid="page-edit-action"][href="/admin/page-translation/%d/edit"]',
            $translation->getId(),
        ));
    }

    private function createMembersPage(): void
    {
        PageFactory::createOne([
            'title' => 'Mitgliederbereich',
            'slug' => 'mitgliederbereich',
            'status' => PageTranslation::STATUS_PUBLISHED,
            'visibility' => Page::VISIBILITY_AUTHENTICATED,
        ]);
    }

    /**
     * Board members erika (with two hospitals) and bert with display names, carla without, a disabled board member
     * and an administrator who is not on the board.
     */
    private function createBoardMembersPage(): void
    {
        $erika = UserFactory::new()->asBoardMember()->create(['username' => 'erika', 'displayName' => 'Erika Muster']);
        UserFactory::new()->asBoardMember()->create(['username' => 'bert', 'displayName' => 'Bert Beispiel']);
        UserFactory::new()->asBoardMember()->create(['username' => 'carla']);
        UserFactory::new()->asBoardMember()->create(['username' => 'disabled', 'isEnabled' => false]);
        UserFactory::new()->asAdmin()->create(['username' => 'admin-only']);
        HospitalFactory::createOne(['name' => 'Klinikum Süd', 'owner' => $erika]);
        HospitalFactory::createOne(['name' => 'Klinikum Nord', 'owner' => $erika]);

        PageFactory::createOne([
            'title' => 'About us',
            'slug' => 'about-us',
            'status' => PageTranslation::STATUS_PUBLISHED,
            'visibility' => Page::VISIBILITY_PUBLIC,
            'content' => [['type' => 'board_members', 'data' => []]],
        ]);
    }

    /**
     * @return list<string>
     */
    private function boardMemberNames(Crawler $crawler): array
    {
        return $crawler->filter('[data-testid="board-member"] .fw-bold')->each(static fn (Crawler $name): string => trim($name->text()));
    }

    private function createEditablePage(): PageTranslation
    {
        $page = PageFactory::new()->withoutDefaultTranslation()->create([
            'title' => 'Editable',
            'slug' => 'editable-page',
            'path' => '/editable-page',
            'status' => PageTranslation::STATUS_PUBLISHED,
            'visibility' => Page::VISIBILITY_PUBLIC,
        ]);

        return PageTranslationFactory::createOne([
            'page' => $page,
            'locale' => SupportedLocales::DEFAULT,
            'title' => 'Editable',
            'slug' => 'editable-page',
            'path' => '/editable-page',
            'status' => PageTranslation::STATUS_PUBLISHED,
            'content' => [['type' => 'richtext', 'enabled' => true, 'data' => ['html' => '<p>Edit me</p>']]],
        ]);
    }

    private function createBilingualPage(string $germanStatus = PageTranslation::STATUS_PUBLISHED): void
    {
        $page = PageFactory::new()->withoutDefaultTranslation()->create([
            'title' => 'Guide',
            'slug' => 'guide-root',
            'path' => '/guide-root-legacy',
            'status' => PageTranslation::STATUS_PUBLISHED,
            'visibility' => Page::VISIBILITY_PUBLIC,
        ]);

        PageTranslationFactory::createOne([
            'page' => $page,
            'locale' => SupportedLocales::DEFAULT,
            'title' => 'Guide',
            'slug' => 'guide-en',
            'path' => '/guide-en',
            'status' => PageTranslation::STATUS_PUBLISHED,
            'content' => [['type' => 'richtext', 'enabled' => true, 'data' => ['html' => '<p>Guide EN</p>']]],
        ]);

        PageTranslationFactory::createOne([
            'page' => $page,
            'locale' => SupportedLocales::GERMAN,
            'title' => 'Handbuch',
            'slug' => 'handbuch-de',
            'path' => '/handbuch-de',
            'status' => $germanStatus,
            'content' => [['type' => 'richtext', 'enabled' => true, 'data' => ['html' => '<p>Guide DE</p>']]],
        ]);
    }
}
