<?php

declare(strict_types=1);

namespace App\Statistics\AnalysisExplorer\Application;

use App\Statistics\AnalysisExplorer\Domain\Exception\InvalidExplorerConfigException;
use App\Statistics\AnalysisExplorer\Domain\Exception\SavedExplorerViewForbiddenException;
use App\Statistics\Domain\Entity\SavedExplorerView;
use App\Statistics\GenericAnalysis\Domain\Enum\AnalysisViewVisibility;
use App\Statistics\Infrastructure\Repository\SavedExplorerViewFavoriteRepository;
use App\Statistics\Infrastructure\Repository\SavedExplorerViewRepository;
use App\User\Domain\Entity\User;

final readonly class SavedExplorerViewService
{
    public const string USER_VIEW_CATEGORY = 'My views';

    public function __construct(
        private SavedExplorerViewRepository $repository,
        private SavedExplorerViewFavoriteRepository $favoriteRepository,
        private ExplorerConfigMapper $configMapper,
        private AnalysisViewConfigNormalizer $configNormalizer,
        private AnalysisViewConfigValidator $configValidator,
    ) {
    }

    /**
     * @param array<string, mixed> $appliedState
     */
    public function create(
        User $user,
        string $title,
        array $appliedState,
        ?string $description = null,
        ?string $category = null,
        AnalysisViewVisibility $visibility = AnalysisViewVisibility::Private,
    ): SavedExplorerView {
        $configJson = $this->normalizeStateToConfigJson($appliedState, $user);
        $configJson['title'] = $title;

        $view = new SavedExplorerView(
            slug: null,
            title: $title,
            category: $category ?? self::USER_VIEW_CATEGORY,
            configJson: $configJson,
            description: $description,
            isSystem: false,
            visibility: $visibility,
        );

        $this->repository->save($view);

        return $view;
    }

    /**
     * @param array<string, mixed> $appliedState
     */
    public function update(
        SavedExplorerView $view,
        User $user,
        string $title,
        array $appliedState,
        ?string $description = null,
    ): SavedExplorerView {
        if (!$view->isEditableBy($user)) {
            throw new SavedExplorerViewForbiddenException('User cannot update this explorer view.');
        }

        $configJson = $this->normalizeStateToConfigJson($appliedState, $user);
        $configJson['title'] = $title;

        $view->update(
            title: $title,
            category: $view->getCategory(),
            configJson: $configJson,
            description: $description,
        );
        $this->repository->save($view);

        return $view;
    }

    /**
     * Changes title, description and visibility only. The stored analysis stays as it is, also when it is not
     * available at the moment (ADR 059).
     */
    public function updateDetails(
        SavedExplorerView $view,
        User $user,
        string $title,
        ?string $description,
        AnalysisViewVisibility $visibility,
    ): SavedExplorerView {
        if (!$view->isEditableBy($user)) {
            throw new SavedExplorerViewForbiddenException('User cannot update this explorer view.');
        }

        $view->update(
            title: $title,
            category: $view->getCategory(),
            configJson: [...$view->getConfigJson(), 'title' => $title],
            description: $description,
        );
        $view->setVisibility($visibility);
        $this->repository->save($view);

        return $view;
    }

    public function delete(SavedExplorerView $view, User $user): void
    {
        if (!$view->isEditableBy($user)) {
            throw new SavedExplorerViewForbiddenException('User cannot delete this explorer view.');
        }

        $this->favoriteRepository->deleteForView($view);
        $this->repository->remove($view);
    }

    public function setVisibility(SavedExplorerView $view, User $user, AnalysisViewVisibility $visibility): SavedExplorerView
    {
        if (!$view->isEditableBy($user)) {
            throw new SavedExplorerViewForbiddenException('User cannot update this explorer view.');
        }

        $view->setVisibility($visibility);
        $this->repository->save($view);

        return $view;
    }

    /**
     * @param array<string, mixed> $appliedState
     *
     * @return array<string, mixed>
     */
    private function normalizeStateToConfigJson(array $appliedState, User $user): array
    {
        try {
            $config = $this->configMapper->viewConfigFromState($appliedState, $user);
            $normalized = $this->configNormalizer->normalize($config, $user);
            $this->configValidator->validate($normalized, $user);

            return $this->configMapper->toStateArray($normalized);
        } catch (InvalidExplorerConfigException $exception) {
            throw $exception;
        }
    }
}
