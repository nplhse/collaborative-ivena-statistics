<?php

declare(strict_types=1);

namespace App\Content\Infrastructure\Query;

use App\Content\Application\Contract\PublishedPageStatisticsInterface;
use App\Content\Domain\Entity\PageTranslation;
use App\Content\Domain\Enum\PageContentBlockType;
use App\Content\Infrastructure\Repository\PageTranslationRepository;

final readonly class PublishedPageStatisticsQuery implements PublishedPageStatisticsInterface
{
    public function __construct(
        private PageTranslationRepository $pageTranslationRepository,
    ) {
    }

    #[\Override]
    public function viewIds(): array
    {
        $viewIds = [];
        foreach ($this->pageTranslationRepository->findBy(['status' => PageTranslation::STATUS_PUBLISHED], ['id' => 'ASC']) as $translation) {
            foreach ($translation->getContent() as $block) {
                if (PageContentBlockType::Statistic->value === $block['type'] && ($block['enabled'] ?? true) && is_int($block['data']['viewId'] ?? null)) {
                    $viewIds[] = $block['data']['viewId'];
                }
            }
        }

        return array_values(array_unique($viewIds));
    }
}
