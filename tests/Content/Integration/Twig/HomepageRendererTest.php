<?php

declare(strict_types=1);

namespace App\Tests\Content\Integration\Twig;

use App\Content\Domain\Entity\Page;
use App\Content\Domain\Entity\PageTranslation;
use App\Content\Domain\Enum\PageKey;
use App\Content\Infrastructure\Factory\PageFactory;
use App\Content\Infrastructure\Factory\PageTranslationFactory;
use App\Content\UI\Twig\HomepageRenderer;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * The cache of the homepage for guests (#433). A new user account changes the key figure "users" but no page, so the
 * number shows whether the content came from the cache.
 */
#[ResetDatabase]
final class HomepageRendererTest extends KernelTestCase
{
    public function testTheContentStaysCachedUntilAPageIsSaved(): void
    {
        $translation = $this->createHomepage();
        self::assertSame('0 Users', $this->shownText());

        UserFactory::createOne();
        self::assertSame('0 Users', $this->shownText());

        $translation->setTitle('New title');
        $this->flush();
        self::assertSame('1 Users', $this->shownText());
        self::assertSame('New title', $this->renderer()->forGuests('en')?->title);
    }

    public function testAnAutosavedDraftKeepsTheCache(): void
    {
        $translation = $this->createHomepage();
        $this->shownText();
        UserFactory::createOne();

        $translation->saveDraft([['type' => 'richtext', 'data' => ['html' => '<p>Not public</p>']]]);
        $this->flush();

        self::assertSame('0 Users', $this->shownText());
    }

    public function testAWithdrawnHomepageDisappearsAtOnce(): void
    {
        $translation = $this->createHomepage();
        self::assertNotNull($this->renderer()->forGuests('en'));

        $translation->setStatus(PageTranslation::STATUS_DRAFT);
        $this->flush();

        self::assertNull($this->renderer()->forGuests('en'));
    }

    /** The provider keeps the published pages for the whole request, so the test looks at the cache itself. */
    public function testPublishingClearsTheCache(): void
    {
        $translation = $this->createHomepage(PageTranslation::STATUS_DRAFT);
        $cache = self::getContainer()->get('cache.content.homepage');
        self::assertInstanceOf(CacheItemPoolInterface::class, $cache);
        $cache->save($cache->getItem('marker')->set(true));
        self::assertTrue($cache->hasItem('marker'));

        $translation->setStatus(PageTranslation::STATUS_PUBLISHED);
        $this->flush();

        self::assertFalse($cache->hasItem('marker'));
    }

    public function testEveryLanguageHasItsOwnContent(): void
    {
        $translation = $this->createHomepage();
        PageTranslationFactory::createOne([
            'page' => $translation->getPage(),
            'locale' => 'de',
            'title' => 'Startseite',
            'slug' => 'startseite',
            'status' => PageTranslation::STATUS_PUBLISHED,
            'content' => [],
        ]);

        self::assertSame(
            ['Welcome', 'Startseite', 'Welcome'],
            array_map(fn (string $locale): ?string => $this->renderer()->forGuests($locale)?->title, ['en', 'de', 'en']),
        );
    }

    private function createHomepage(string $status = PageTranslation::STATUS_PUBLISHED): PageTranslation
    {
        $page = PageFactory::createOne([
            'title' => 'Welcome',
            'slug' => 'welcome',
            'key' => PageKey::Home,
            'status' => $status,
            'content' => [['type' => 'key_figures', 'data' => ['figure1' => 'users']]],
        ]);
        self::assertInstanceOf(Page::class, $page);

        return $page->translation('en') ?? throw new \LogicException('The homepage has no English translation.');
    }

    private function shownText(): string
    {
        return trim((string) preg_replace('/\s+/', ' ', strip_tags(preg_replace('~<h1.*?</h1>~s', '', (string) $this->renderer()->forGuests('en')?->html) ?? '')));
    }

    private function renderer(): HomepageRenderer
    {
        return self::getContainer()->get(HomepageRenderer::class);
    }

    private function flush(): void
    {
        self::getContainer()->get(EntityManagerInterface::class)->flush();
    }
}
