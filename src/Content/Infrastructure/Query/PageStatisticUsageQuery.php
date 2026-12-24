<?php

declare(strict_types=1);

namespace App\Content\Infrastructure\Query;

use App\Content\Application\Page\PageAccessChecker;
use App\Content\Application\Page\PageContentStatistics;
use App\Content\Domain\Entity\Page;
use App\Content\Infrastructure\Repository\PageTranslationRepository;
use App\Statistics\AnalysisExplorer\Application\PublicAnalysis\PublicAnalysisUsage;
use App\Statistics\AnalysisExplorer\Application\PublicAnalysis\PublicAnalysisUsageInterface;
use Symfony\Bundle\SecurityBundle\Security;

final readonly class PageStatisticUsageQuery implements PublicAnalysisUsageInterface
{
    public function __construct(
        private PageTranslationRepository $pageTranslationRepository,
        private PageAccessChecker $accessChecker,
        private Security $security,
    ) {
    }

    #[\Override]
    public function ofView(int $viewId, string $locale): PublicAnalysisUsage
    {
        $isAdmin = $this->security->isGranted('ROLE_ADMIN');
        $titles = [];
        $usedPages = [];
        foreach ($this->pageTranslationRepository->findBy([], ['id' => 'ASC']) as $translation) {
            $page = $translation->getPage();
            $isInContent = \in_array($viewId, PageContentStatistics::viewIds($translation->getContent()), true);
            $isInDraft = \in_array($viewId, PageContentStatistics::viewIds($translation->getDraftContent() ?? []), true);
            if (!$page instanceof Page || (!$isInContent && !$isInDraft)) {
                continue;
            }

            $pageId = (int) $page->getId();
            $usedPages[$pageId] = true;
            if (!$isAdmin && (!$isInContent || !$this->accessChecker->canView($page, $translation))) {
                continue;
            }

            if (!isset($titles[$pageId]) || $locale === $translation->getLocale()) {
                $titles[$pageId] = (string) $translation->getTitle();
            }
        }

        return new PublicAnalysisUsage(array_values($titles), \count($usedPages) - \count($titles));
    }
}
