<?php

declare(strict_types=1);

namespace App\Statistics\AnalysisExplorer\Application;

use App\Statistics\Application\DTO\StatisticsFilterPeriod;
use App\Statistics\Domain\Entity\SavedExplorerView;
use App\Statistics\Infrastructure\Repository\SavedExplorerViewRepository;
use App\User\Domain\Entity\User;
use App\User\Infrastructure\Repository\UserRepository;

final readonly class ExplorerSystemViewSeeder
{
    private const string ADMIN_USERNAME = 'admin';

    public function __construct(
        private SavedExplorerViewRepository $repository,
        private ExplorerConfigMapper $configMapper,
        private UserRepository $userRepository,
    ) {
    }

    /**
     * @param list<string>|null $slugs  the system views to sync; null syncs all of them
     * @param bool              $dryRun counts what would be created or updated without saving anything
     *
     * @throws \InvalidArgumentException when a slug names no system view
     */
    public function sync(?array $slugs = null, bool $dryRun = false): ExplorerSystemViewSyncResult
    {
        $definitions = $this->definitions($slugs);
        $admin = $this->resolveAdminUser();
        $created = 0;
        $updated = 0;
        $skipped = 0;

        foreach ($definitions as $definition) {
            $slug = $definition['slug'];
            $titleKey = self::titleKey($slug);
            $descriptionKey = self::descriptionKey($slug);
            $preferences = $definition['preferences'];
            $preferences['title'] = $titleKey;

            $configJson = $this->configMapper->toStateArray(
                $this->configMapper->buildViewConfig(
                    $this->defaultFilterState(),
                    $preferences,
                    null,
                ),
            );
            $configJson['title'] = $titleKey;
            $category = $definition['category'];

            $existing = $this->repository->findBySlug($slug);
            if (!$existing instanceof SavedExplorerView) {
                if ($dryRun) {
                    ++$created;
                    continue;
                }

                $view = new SavedExplorerView(
                    slug: $slug,
                    title: $titleKey,
                    category: $category,
                    configJson: $configJson,
                    description: $descriptionKey,
                    isSystem: true,
                );
                $view->setCreatedBy($admin);
                $this->repository->save($view);
                ++$created;
                continue;
            }

            if ($this->isUpToDate($existing, $definition, $configJson, $admin)) {
                ++$skipped;
                continue;
            }

            if ($dryRun) {
                ++$updated;
                continue;
            }

            $existing->update(
                title: $titleKey,
                category: $category,
                configJson: $configJson,
                description: $descriptionKey,
            );
            if (!$existing->getCreatedBy() instanceof User) {
                $existing->setCreatedBy($admin);
            }
            $existing->setUpdatedBy($admin);
            $this->repository->save($existing);
            ++$updated;
        }

        return new ExplorerSystemViewSyncResult($created, $updated, $skipped);
    }

    /**
     * @return array<string, mixed>
     */
    private function defaultFilterState(): array
    {
        return [
            'scope' => ['group' => 'public', 'detail' => null],
            'period' => ['type' => StatisticsFilterPeriod::Last12Months->value, 'year' => null, 'quarter' => null, 'month' => null],
        ];
    }

    private function resolveAdminUser(): User
    {
        $admin = $this->userRepository->findOneBy(['username' => self::ADMIN_USERNAME]);
        if (!$admin instanceof User) {
            throw new \RuntimeException(sprintf('Explorer system views require an admin user with username "%s".', self::ADMIN_USERNAME));
        }

        return $admin;
    }

    /**
     * @param array{slug: string, category: string, preferences: array<string, mixed>} $definition
     * @param array<string, mixed>                                                     $configJson
     */
    private function isUpToDate(SavedExplorerView $existing, array $definition, array $configJson, User $admin): bool
    {
        $slug = $definition['slug'];

        return $existing->getTitle() === self::titleKey($slug)
            && $existing->getDescription() === self::descriptionKey($slug)
            && $definition['category'] === $existing->getCategory()
            && $existing->isSystem()
            && $existing->getConfigJson() === $configJson
            && $existing->wasCreatedBy($admin);
    }

    /**
     * @param list<string>|null $slugs
     *
     * @return list<array{slug: string, category: string, preferences: array<string, mixed>}>
     */
    private function definitions(?array $slugs): array
    {
        $definitions = ExplorerSystemViewDefinitions::all();
        if (null === $slugs) {
            return $definitions;
        }

        $unknown = array_diff($slugs, array_column($definitions, 'slug'));
        if ([] !== $unknown) {
            throw new \InvalidArgumentException(sprintf('Unknown explorer system view(s): %s.', implode(', ', $unknown)));
        }

        return array_values(array_filter(
            $definitions,
            static fn (array $definition): bool => \in_array($definition['slug'], $slugs, true),
        ));
    }

    public static function titleKey(string $slug): string
    {
        return 'stats.analysis_explorer.system_view.'.$slug.'.title';
    }

    public static function descriptionKey(string $slug): string
    {
        return 'stats.analysis_explorer.system_view.'.$slug.'.description';
    }
}
