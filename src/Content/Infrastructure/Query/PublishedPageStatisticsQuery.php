<?php

declare(strict_types=1);

namespace App\Content\Infrastructure\Query;

use App\Content\Application\Contract\PublishedPageStatisticsInterface;
use App\Content\Application\Page\PageContentStatistics;
use App\Content\Domain\Entity\PageTranslation;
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
            $viewIds = [...$viewIds, ...PageContentStatistics::viewIds($translation->getContent())];
        }

        return array_values(array_unique($viewIds));
    }
}
