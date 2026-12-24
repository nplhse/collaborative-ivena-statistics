<?php

declare(strict_types=1);

namespace App\Statistics\AnalysisExplorer\Application;

use App\Statistics\AnalysisExplorer\Application\Comparison\ExplorerReferenceComparisonPolicy;
use App\Statistics\AnalysisExplorer\Application\Comparison\ReferenceComparisonDecision;
use App\Statistics\AnalysisExplorer\Domain\AnalysisViewConfig;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisAxisRef;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDataSourceKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisMetricKey;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\StatisticsQueryValue;
use App\Statistics\Domain\Entity\SavedExplorerView;
use App\Statistics\Infrastructure\Repository\SavedExplorerViewRepository;
use App\User\Domain\Entity\User;

final readonly class SavedExplorerViewLoader
{
    private const string INVALID_CONFIG_WARNING = 'stats.analysis_explorer.saved_view.invalid_config';

    private const string UNAVAILABLE_WARNING = 'stats.analysis_explorer.saved_view.unavailable';

    public function __construct(
        private ExplorerReferenceComparisonPolicy $referenceComparisonPolicy,
        private SavedExplorerViewRepository $repository,
        private ExplorerConfigMapper $configMapper,
        private DefaultAnalysisViewFactoryRegistry $defaultAnalysisViewFactory,
        private SavedExplorerViewLabelResolver $labelResolver,
        private DataSourceCapabilitiesRegistry $capabilitiesRegistry,
    ) {
    }

    public function load(
        string $viewKey,
        StatisticsFilter $filter,
        ?User $user,
        ?AnalysisDataSourceKey $requestedDataSource = null,
        bool $viewerIsParticipant = false,
        bool $applyPageScope = false,
    ): SavedExplorerViewLoadResult {
        $defaultSource = $requestedDataSource ?? AnalysisDataSourceKey::Allocations;

        $savedView = $this->resolveView($viewKey);
        if (!$savedView instanceof SavedExplorerView) {
            return new SavedExplorerViewLoadResult(
                state: $this->configMapper->toStateArray($this->defaultAnalysisViewFactory->createDefault($defaultSource, $filter)),
                notFound: true,
            );
        }

        if (!$savedView->isAccessibleBy($user, $viewerIsParticipant)) {
            return new SavedExplorerViewLoadResult(
                state: $this->configMapper->toStateArray($this->defaultAnalysisViewFactory->createDefault($defaultSource, $filter)),
                notFound: true,
            );
        }

        $configJson = $savedView->getConfigJson();
        if (!$this->isStructurallyValid($configJson)) {
            return new SavedExplorerViewLoadResult(
                state: $this->configMapper->toStateArray($this->defaultAnalysisViewFactory->createDefault($defaultSource, $filter)),
                warnings: [self::INVALID_CONFIG_WARNING],
                view: $savedView,
                usedFallback: true,
            );
        }

        $savedDataSource = AnalysisDataSourceKey::tryFrom((string) ($configJson['dataSource'] ?? 'allocations'))
            ?? AnalysisDataSourceKey::Allocations;
        if ($requestedDataSource instanceof AnalysisDataSourceKey && $savedDataSource !== $requestedDataSource) {
            return new SavedExplorerViewLoadResult(
                state: $this->configMapper->toStateArray($this->defaultAnalysisViewFactory->createDefault($requestedDataSource, $filter)),
                warnings: ['stats.analysis_explorer.saved_view.data_source_mismatch'],
                view: $savedView,
                usedFallback: true,
            );
        }

        try {
            $state = $configJson;
            if ($applyPageScope) {
                $this->applyFilterOverlay($state, $filter);
            }
            $config = $this->configMapper->viewConfigFromState($state, $user);
            if (!$this->isAvailable($config, $state, $user)) {
                return new SavedExplorerViewLoadResult(
                    state: $this->configMapper->toStateArray($this->defaultAnalysisViewFactory->createDefault($savedDataSource, $filter)),
                    warnings: [self::UNAVAILABLE_WARNING],
                    view: $savedView,
                    usedFallback: true,
                );
            }

            // The page gets the configuration effective for this viewer, never the stored comparison (#1346).
            $comparison = $this->referenceComparisonPolicy->effective($config, $user);
            $state = $this->configMapper->toStateArray($comparison->config);
            if ($savedView->isSystem()) {
                $state['title'] = $this->labelResolver->title($savedView);
            }

            return new SavedExplorerViewLoadResult(
                state: $state,
                warnings: $comparison->dropped ? [ReferenceComparisonDecision::NOTICE_KEY] : [],
                view: $savedView,
            );
        } catch (\Throwable) {
            return new SavedExplorerViewLoadResult(
                state: $this->configMapper->toStateArray($this->defaultAnalysisViewFactory->createDefault($defaultSource, $filter)),
                warnings: [self::INVALID_CONFIG_WARNING],
                view: $savedView,
                usedFallback: true,
            );
        }
    }

    /**
     * Whether the viewer can use the stored dimensions and the stored plugin measure (ADR 059). The mapper replaces an
     * unavailable measure by the default metric, so the measure comes from the stored state.
     *
     * @param array<string, mixed> $state
     */
    private function isAvailable(AnalysisViewConfig $config, array $state, ?User $user): bool
    {
        $capabilities = $this->capabilitiesRegistry->capabilitiesFor($config->dataSourceKey, $user, $config->statisticsFilter);
        if (!$capabilities->supportsAxis($config->rowAxis)
            || ($config->columnAxis instanceof AnalysisAxisRef && !$capabilities->supportsAxis($config->columnAxis))) {
            return false;
        }

        return AnalysisMetricKey::MeasureDistribution->value !== ($state['query']['visualMetric'] ?? null)
            || $capabilities->supportsMeasure($state['query']['measure'] ?? null);
    }

    private function resolveView(string $viewKey): ?SavedExplorerView
    {
        if ('' === trim($viewKey)) {
            return null;
        }

        if (ctype_digit($viewKey)) {
            $id = StatisticsQueryValue::parsePositiveInt($viewKey);

            return null !== $id ? $this->repository->find($id) : null;
        }

        return $this->repository->findBySlug($viewKey);
    }

    /**
     * @param array<string, mixed> $configJson
     */
    private function isStructurallyValid(array $configJson): bool
    {
        if (!isset($configJson['schemaVersion'], $configJson['dataSource'], $configJson['query'], $configJson['presentation'])) {
            return false;
        }

        if (!\is_array($configJson['query']) || !\is_array($configJson['presentation'])) {
            return false;
        }

        if (!isset($configJson['query']['rows']) && !isset($configJson['query']['dimension'])) {
            return false;
        }

        return isset($configJson['query']['metric'])
            || (isset($configJson['query']['metrics'], $configJson['query']['visualMetric']));
    }

    /**
     * @param array<string, mixed> $state
     */
    private function applyFilterOverlay(array &$state, StatisticsFilter $filter): void
    {
        $filterState = $this->configMapper->filterToStateArray($filter);
        if (!isset($state['query']) || !\is_array($state['query'])) {
            $state['query'] = [];
        }

        $state['query']['scope'] = $filterState['scope'];
        $state['query']['period'] = $filterState['period'];
    }
}
