<?php

declare(strict_types=1);

namespace App\Content\UI\Twig;

use App\Content\Application\Page\PageNavigationProvider;
use App\Content\Application\Page\PageTranslationResolver;
use App\Content\Domain\Entity\Page;
use App\Content\Domain\Entity\PageTranslation;
use App\Content\Domain\Enum\PageKey;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Twig\Environment;

/**
 * Renders the content of the homepage (#433). What guests see is cached per language;
 * {@see \App\Content\Infrastructure\Doctrine\HomepageCacheInvalidationListener} clears the cache when a page changes.
 */
final readonly class HomepageRenderer
{
    /** Limits the age of what changes without a page: the key figures and the board members. */
    private const int CACHE_TTL_SECONDS = 3600;

    public function __construct(
        private PageNavigationProvider $pageNavigationProvider,
        private PageTranslationResolver $pageTranslationResolver,
        private Environment $twig,
        #[Autowire(service: 'cache.content.homepage')]
        private CacheInterface $cache,
        #[Autowire(param: 'app.version')]
        private string $appVersion,
    ) {
    }

    /** Call it for guests only: the result is shared by all of them. Null when no homepage is published. */
    public function forGuests(string $locale): ?HomepageView
    {
        // A release can change the block templates, so its version is part of the key.
        return $this->cache->get(hash('xxh128', $this->appVersion.'|'.$locale), function (ItemInterface $item) use ($locale): ?HomepageView {
            $item->expiresAfter(self::CACHE_TTL_SECONDS);

            $page = $this->pageNavigationProvider->getPageByKey(PageKey::Home);
            $translation = $page instanceof Page ? $this->pageTranslationResolver->resolveForDisplay($page, $locale) : null;

            return $translation instanceof PageTranslation ? $this->render($translation) : null;
        });
    }

    public function render(PageTranslation $translation): HomepageView
    {
        return new HomepageView(
            (string) $translation->getTitle(),
            $translation->getSummary(),
            $this->twig->render('@Content/page/_home_content.html.twig', ['translation' => $translation]),
        );
    }
}
