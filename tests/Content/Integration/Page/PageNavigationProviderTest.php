<?php

declare(strict_types=1);

namespace App\Tests\Content\Integration\Page;

use App\Content\Application\Page\DTO\PageNavigationLink;
use App\Content\Application\Page\DTO\PublishedPageLink;
use App\Content\Application\Page\PageNavigationProvider;
use App\Content\Domain\Entity\Page;
use App\Content\Domain\Entity\PageTranslation;
use App\Content\Domain\Enum\PageKey;
use App\Content\Infrastructure\Factory\PageFactory;
use App\User\Domain\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

#[ResetDatabase]
final class PageNavigationProviderTest extends KernelTestCase
{
    use Factories;

    private PageNavigationProvider $provider;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->provider = self::getContainer()->get(PageNavigationProvider::class);
    }

    public function testGetUrlByKeyUsesPagePathNotSlug(): void
    {
        $parent = PageFactory::createOne([
            'slug' => 'legal',
            'status' => PageTranslation::STATUS_PUBLISHED,
            'visibility' => Page::VISIBILITY_PUBLIC,
        ]);

        PageFactory::createOne([
            'parent' => $parent,
            'slug' => 'imprint-custom',
            'key' => PageKey::Imprint,
            'status' => PageTranslation::STATUS_PUBLISHED,
            'visibility' => Page::VISIBILITY_PUBLIC,
        ]);

        $url = $this->provider->getUrlByKey(PageKey::Imprint);

        self::assertNotNull($url);
        self::assertStringContainsString('/legal/imprint-custom', $url);
        self::assertStringNotContainsString('/imprint-slug', $url);
    }

    public function testGetUrlByKeyReturnsNullForDraftPage(): void
    {
        PageFactory::createOne([
            'slug' => 'features-draft',
            'path' => '/features-draft',
            'key' => PageKey::Features,
            'status' => PageTranslation::STATUS_DRAFT,
            'visibility' => Page::VISIBILITY_PUBLIC,
        ]);

        self::assertNull($this->provider->getUrlByKey(PageKey::Features));
    }

    public function testGetUrlByKeyReturnsNullForAuthenticatedOnlyPageForGuest(): void
    {
        PageFactory::createOne([
            'slug' => 'about-auth',
            'path' => '/about-auth',
            'key' => PageKey::About,
            'status' => PageTranslation::STATUS_PUBLISHED,
            'visibility' => Page::VISIBILITY_AUTHENTICATED,
        ]);

        self::assertNull($this->provider->getUrlByKey(PageKey::About));
    }

    public function testGetHeaderPagesOnlyIncludesVisiblePublishedPages(): void
    {
        PageFactory::createOne([
            'slug' => 'about-public',
            'path' => '/about-public',
            'key' => PageKey::About,
            'status' => PageTranslation::STATUS_PUBLISHED,
            'visibility' => Page::VISIBILITY_PUBLIC,
            'title' => 'About us',
        ]);

        PageFactory::createOne([
            'slug' => 'features-draft',
            'path' => '/features-draft',
            'key' => PageKey::Features,
            'status' => PageTranslation::STATUS_DRAFT,
            'visibility' => Page::VISIBILITY_PUBLIC,
            'title' => 'Features',
        ]);

        $headerPages = $this->provider->getHeaderPages();

        self::assertCount(1, $headerPages);
        self::assertSame(PageKey::About, $headerPages[0]->key);
        self::assertSame('About us', $headerPages[0]->label);
    }

    public function testGetHeaderPagesShowsAboutFeaturesAndFaqToGuests(): void
    {
        $this->createAboutFeaturesAndFaqPages();

        $headerPages = $this->provider->getHeaderPages();

        self::assertSame(
            [PageKey::About, PageKey::Features, PageKey::Faq],
            array_map(static fn (PageNavigationLink $link): PageKey => $link->key, $headerPages),
        );
    }

    public function testGetHeaderPagesHidesAboutAndFeaturesForAuthenticatedUsers(): void
    {
        $this->createAboutFeaturesAndFaqPages();
        $this->signIn('nav-user');

        $headerPages = $this->provider->getHeaderPages();

        self::assertSame([PageKey::Faq], array_map(static fn (PageNavigationLink $link): PageKey => $link->key, $headerPages));
    }

    public function testGetFooterPagesRespectsKeyOrder(): void
    {
        PageFactory::createOne([
            'slug' => 'terms-footer',
            'path' => '/terms-footer',
            'key' => PageKey::Terms,
            'status' => PageTranslation::STATUS_PUBLISHED,
            'visibility' => Page::VISIBILITY_PUBLIC,
        ]);

        PageFactory::createOne([
            'slug' => 'imprint-footer',
            'path' => '/imprint-footer',
            'key' => PageKey::Imprint,
            'status' => PageTranslation::STATUS_PUBLISHED,
            'visibility' => Page::VISIBILITY_PUBLIC,
        ]);

        $keys = array_map(
            static fn (PageNavigationLink $link): PageKey => $link->key,
            $this->provider->getFooterPages(),
        );

        self::assertSame([PageKey::Imprint, PageKey::Terms], $keys);
    }

    public function testGetVisiblePublishedPageLinksShowsGuestsOnlyPublicPagesWithoutKey(): void
    {
        $this->createPublicAndMembersOnlyPages();

        $links = $this->provider->getVisiblePublishedPageLinks();

        $labels = array_map(static fn (PublishedPageLink $link): string => $link->label, $links);
        self::assertContains('Public guide', $labels);
        self::assertNotContains('Members only', $labels);
    }

    public function testGetVisiblePublishedPageLinksShowsSignedInUsersMembersOnlyPages(): void
    {
        $this->createPublicAndMembersOnlyPages();
        $this->signIn('page-nav-user');

        $links = $this->provider->getVisiblePublishedPageLinks();

        $labels = array_map(static fn (PublishedPageLink $link): string => $link->label, $links);
        self::assertContains('Public guide', $labels);
        self::assertContains('Members only', $labels);
    }

    public function testGetVisiblePublishedPageTreePreservesHierarchy(): void
    {
        $parent = PageFactory::createOne([
            'title' => 'Documentation',
            'slug' => 'documentation',
            'path' => '/documentation',
            'key' => null,
            'status' => PageTranslation::STATUS_PUBLISHED,
            'visibility' => Page::VISIBILITY_PUBLIC,
            'sortOrder' => 1,
        ]);

        PageFactory::createOne([
            'title' => 'Getting started',
            'slug' => 'getting-started',
            'path' => '/documentation/getting-started',
            'parent' => $parent,
            'key' => null,
            'status' => PageTranslation::STATUS_PUBLISHED,
            'visibility' => Page::VISIBILITY_PUBLIC,
            'sortOrder' => 1,
        ]);

        $tree = $this->provider->getVisiblePublishedPageTree();

        self::assertCount(1, $tree);
        self::assertSame('Documentation', $tree[0]->label);
        self::assertCount(1, $tree[0]->children);
        self::assertSame('Getting started', $tree[0]->children[0]->label);
    }

    public function testLinksForKeysReturnsOnlyVisibleValidKeys(): void
    {
        PageFactory::createOne([
            'title' => 'FAQ page',
            'slug' => 'faq-links',
            'key' => PageKey::Faq,
            'status' => PageTranslation::STATUS_PUBLISHED,
            'visibility' => Page::VISIBILITY_PUBLIC,
        ]);

        PageFactory::createOne([
            'title' => 'Draft imprint',
            'slug' => 'imprint-draft-links',
            'key' => PageKey::Imprint,
            'status' => PageTranslation::STATUS_DRAFT,
            'visibility' => Page::VISIBILITY_PUBLIC,
        ]);

        $links = $this->provider->linksForKeys(PageKey::Faq->value, 'not-a-key', PageKey::Imprint->value);

        self::assertCount(1, $links);
        self::assertSame('FAQ page', $links[0]['label']);
        self::assertStringContainsString('/faq-links', $links[0]['url']);
    }

    private function createAboutFeaturesAndFaqPages(): void
    {
        PageFactory::createOne([
            'slug' => 'about-public',
            'path' => '/about-public',
            'key' => PageKey::About,
            'status' => PageTranslation::STATUS_PUBLISHED,
            'visibility' => Page::VISIBILITY_PUBLIC,
            'title' => 'About us',
        ]);
        PageFactory::createOne([
            'slug' => 'features-public',
            'path' => '/features-public',
            'key' => PageKey::Features,
            'status' => PageTranslation::STATUS_PUBLISHED,
            'visibility' => Page::VISIBILITY_PUBLIC,
            'title' => 'Features',
        ]);
        PageFactory::createOne([
            'slug' => 'faq-public',
            'path' => '/faq-public',
            'key' => PageKey::Faq,
            'status' => PageTranslation::STATUS_PUBLISHED,
            'visibility' => Page::VISIBILITY_PUBLIC,
            'title' => 'FAQ',
        ]);
    }

    private function createPublicAndMembersOnlyPages(): void
    {
        PageFactory::createOne([
            'title' => 'Public guide',
            'slug' => 'public-guide',
            'path' => '/guides/public-guide',
            'key' => null,
            'status' => PageTranslation::STATUS_PUBLISHED,
            'visibility' => Page::VISIBILITY_PUBLIC,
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

    private function signIn(string $username): void
    {
        $user = UserFactory::createOne(['username' => $username]);
        self::getContainer()->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
    }
}
