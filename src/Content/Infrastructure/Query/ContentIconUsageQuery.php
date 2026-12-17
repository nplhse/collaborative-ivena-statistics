<?php

declare(strict_types=1);

namespace App\Content\Infrastructure\Query;

use App\Content\Application\Contract\ContentIconUsageQueryInterface;
use App\Content\Application\Icon\ContentIconUsage;
use App\Content\Domain\Entity\PageTranslation;
use App\Content\Domain\Enum\PageContentBlockType;
use App\Content\Infrastructure\Repository\PageRepository;
use App\Content\Infrastructure\Repository\PageTranslationRepository;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * Reads the icons stored in pages, help articles, highlight blocks and cards (#2569). Pages are few, so it loads them
 * all.
 *
 * @psalm-suppress UnusedClass Wired via #[AsAlias] for ContentIconUsageQueryInterface.
 */
#[AsAlias(ContentIconUsageQueryInterface::class)]
final readonly class ContentIconUsageQuery implements ContentIconUsageQueryInterface
{
    /** @psalm-suppress PossiblyUnusedMethod Symfony autowires this service */
    public function __construct(
        private PageRepository $pages,
        private PageTranslationRepository $translations,
    ) {
    }

    /**
     * @return list<ContentIconUsage>
     */
    #[\Override]
    public function find(): array
    {
        $usages = [];

        foreach ($this->pages->findBy([], ['id' => 'ASC']) as $page) {
            $icon = trim((string) $page->getIcon());
            if ('' !== $icon) {
                $usages[] = new ContentIconUsage(sprintf('Page %d', (int) $page->getId()), $icon);
            }
        }

        foreach ($this->translations->findBy([], ['id' => 'ASC']) as $translation) {
            array_push($usages, ...$this->blockIcons($translation));
        }

        return $usages;
    }

    /**
     * @return list<ContentIconUsage>
     */
    private function blockIcons(PageTranslation $translation): array
    {
        $prefix = sprintf('Page translation %d (%s)', (int) $translation->getId(), (string) $translation->getLocale());
        $usages = [];

        foreach ($translation->getContent() as $index => $block) {
            $type = $block['type'];
            $data = $block['data'];
            $position = $index + 1;

            if (PageContentBlockType::Highlight->value === $type && 'custom' === ($data['iconMode'] ?? null)) {
                $icon = trim(\is_string($data['icon'] ?? null) ? $data['icon'] : '');
                if ('' !== $icon) {
                    $usages[] = new ContentIconUsage(sprintf('%s, block %d', $prefix, $position), $icon);
                }
            }

            if (PageContentBlockType::Cards->value === $type && \is_array($data['items'] ?? null)) {
                foreach (array_values($data['items']) as $card => $item) {
                    $icon = \is_array($item) && \is_string($item['icon'] ?? null) ? trim($item['icon']) : '';
                    if ('' !== $icon) {
                        $usages[] = new ContentIconUsage(sprintf('%s, block %d, card %d', $prefix, $position, $card + 1), $icon);
                    }
                }
            }
        }

        return $usages;
    }
}
