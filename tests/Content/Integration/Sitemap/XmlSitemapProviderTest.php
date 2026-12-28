<?php

declare(strict_types=1);

namespace App\Tests\Content\Integration\Sitemap;

use App\Content\Application\Sitemap\DTO\XmlSitemapUrl;
use App\Content\Application\Sitemap\XmlSitemapProvider;
use App\Content\Domain\Entity\Page;
use App\Content\Domain\Entity\PageTranslation;
use App\Content\Domain\Enum\PageKey;
use App\Content\Domain\Enum\PostStatus;
use App\Content\Infrastructure\Factory\PageFactory;
use App\Content\Infrastructure\Factory\PostFactory;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class XmlSitemapProviderTest extends KernelTestCase
{
    use ClockSensitiveTrait;

    private XmlSitemapProvider $provider;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->provider = self::getContainer()->get(XmlSitemapProvider::class);
    }

    public function testGetUrlsIncludesStaticPublicContentAndExcludesNonPublicEntries(): void
    {
        self::mockTime('2026-05-15 10:00:00');
        PageFactory::createOne([
            'slug' => 'sitemap-public-page',
            'path' => '/sitemap-public-page',
            'status' => PageTranslation::STATUS_PUBLISHED,
            'visibility' => Page::VISIBILITY_PUBLIC,
        ]);

        PageFactory::createOne([
            'slug' => 'sitemap-auth-page',
            'path' => '/sitemap-auth-page',
            'status' => PageTranslation::STATUS_PUBLISHED,
            'visibility' => Page::VISIBILITY_AUTHENTICATED,
        ]);

        PageFactory::createOne([
            'slug' => 'sitemap-draft-page',
            'path' => '/sitemap-draft-page',
            'status' => PageTranslation::STATUS_DRAFT,
            'visibility' => Page::VISIBILITY_PUBLIC,
        ]);

        PageFactory::createOne(['slug' => 'sitemap-home', 'path' => '/sitemap-home', 'key' => PageKey::Home]);

        PostFactory::createOne([
            'slug' => 'sitemap-visible-post',
            'status' => PostStatus::PUBLISHED,
            'publishedAt' => new \DateTimeImmutable('2026-05-15 09:00:00'),
        ]);

        PostFactory::createOne([
            'slug' => 'sitemap-future-post',
            'status' => PostStatus::PUBLISHED,
            'publishedAt' => new \DateTimeImmutable('2026-05-16 10:00:00'),
        ]);

        PostFactory::createOne([
            'slug' => 'sitemap-draft-post',
            'status' => PostStatus::DRAFT,
            'publishedAt' => new \DateTimeImmutable('2026-05-14 10:00:00'),
        ]);

        $urls = $this->provider->getUrls();

        $paths = array_map(static fn (XmlSitemapUrl $url): string|false|null => parse_url($url->loc, \PHP_URL_PATH), $urls);
        self::assertContains('/', $paths);
        self::assertContains('/blog', $paths);
        self::assertContains('/sitemap-public-page', $paths);
        self::assertContains('/blog/sitemap-visible-post', $paths);
        self::assertNotContains('/sitemap-auth-page', $paths);
        self::assertNotContains('/sitemap-draft-page', $paths);
        self::assertNotContains('/sitemap-home', $paths, 'the homepage is listed as /');
        self::assertNotContains('/blog/sitemap-future-post', $paths);
        self::assertNotContains('/blog/sitemap-draft-post', $paths);
        self::assertNotContains('/login', $paths);
        self::assertNotContains('/statistics', $paths);
    }
}
