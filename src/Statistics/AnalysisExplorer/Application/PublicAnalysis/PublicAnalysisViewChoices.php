<?php

declare(strict_types=1);

namespace App\Statistics\AnalysisExplorer\Application\PublicAnalysis;

use App\Statistics\Domain\Entity\SavedExplorerView;
use App\Statistics\Infrastructure\Repository\SavedExplorerViewRepository;
use App\User\Domain\Entity\User;

/**
 * The saved views an editor can choose for a public page (#1801).
 */
final readonly class PublicAnalysisViewChoices
{
    public function __construct(
        private SavedExplorerViewRepository $repository,
        private PublicAnalysisPolicy $policy,
    ) {
    }

    /**
     * Own views first, each part sorted by title.
     *
     * @return list<PublicAnalysisViewChoice>
     */
    public function forEditor(?User $editor): array
    {
        $own = [];
        $others = [];
        foreach ($this->repository->findPublicSavedByUsers() as $view) {
            if (!$this->policy->allows($view)) {
                continue;
            }

            $choice = $this->choice($view, $editor);
            if ($choice->isOwn) {
                $own[] = $choice;
            } else {
                $others[] = $choice;
            }
        }

        return [...$own, ...$others];
    }

    private function choice(SavedExplorerView $view, ?User $editor): PublicAnalysisViewChoice
    {
        return new PublicAnalysisViewChoice(
            (int) $view->getId(),
            $view->getTitle(),
            $view->getCreatedBy()?->getUserIdentifier(),
            $editor instanceof User && $view->wasCreatedBy($editor),
        );
    }
}
