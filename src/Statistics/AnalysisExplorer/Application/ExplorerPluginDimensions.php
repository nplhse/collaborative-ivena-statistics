<?php

declare(strict_types=1);

namespace App\Statistics\AnalysisExplorer\Application;

use App\Statistics\Application\Contract\HospitalAccessInterface;
use App\Statistics\Application\Contract\PluginAggregateAccessInterface;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\DTO\StatisticsFilterScope;
use App\Statistics\Application\FactSource\EncounterFactSourceRegistry;
use App\Statistics\GenericAnalysis\Domain\DTO\AnalysisDimension;
use App\Statistics\GenericAnalysis\Domain\DTO\FactSourceJoin;
use App\Statistics\GenericAnalysis\Registry\DimensionRegistry;
use App\User\Domain\Entity\User;
use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * The plugin dimensions the Analysis Explorer offers (ADR 059, policy `OwnHospitals`): only for a scope of the user's
 * own hospitals, "my hospitals" or one hospital, and only when the user may see the plugin's aggregates for every
 * hospital of that scope. Each plugin is a group of its own, named after its plugin record.
 */
final class ExplorerPluginDimensions
{
    /** @var array<string, TranslatableInterface>|null */
    private ?array $groupLabels = null;

    public function __construct(
        private readonly DimensionRegistry $dimensionRegistry,
        private readonly EncounterFactSourceRegistry $factSources,
        private readonly HospitalAccessInterface $hospitalAccess,
        private readonly PluginAggregateAccessInterface $aggregateAccess,
    ) {
    }

    /**
     * @return list<AnalysisDimension>
     */
    public function all(): array
    {
        return array_values(array_filter(
            $this->dimensionRegistry->all(),
            static fn (AnalysisDimension $dimension): bool => $dimension->factSource instanceof FactSourceJoin,
        ));
    }

    /**
     * @return list<AnalysisDimension>
     */
    public function allowedFor(?User $user, StatisticsFilter $filter): array
    {
        if (!$user instanceof User) {
            return [];
        }

        $hospitalIds = $this->ownHospitalIds($user, $filter);
        $allowedPlugins = [];
        $dimensions = [];
        foreach ($this->all() as $dimension) {
            $join = $dimension->factSource;
            if (!$join instanceof FactSourceJoin) {
                continue;
            }

            $allowedPlugins[$join->pluginKey] ??= $this->aggregateAccess->canViewAggregates($user, $join->pluginKey, $hospitalIds);
            if ($allowedPlugins[$join->pluginKey]) {
                $dimensions[] = $dimension;
            }
        }

        return $dimensions;
    }

    public function isPluginDimension(string $key): bool
    {
        return $this->dimensionRegistry->has($key) && $this->dimensionRegistry->get($key)->factSource instanceof FactSourceJoin;
    }

    public function label(string $key): ?TranslatableInterface
    {
        return $this->isPluginDimension($key) ? $this->dimensionRegistry->get($key)->label : null;
    }

    public function groupLabel(string $key): ?TranslatableInterface
    {
        if (!$this->isPluginDimension($key)) {
            return null;
        }

        $pluginKey = $this->dimensionRegistry->get($key)->factSource?->pluginKey;

        return null === $pluginKey ? null : ($this->groupLabels()[$pluginKey] ?? null);
    }

    /**
     * @return list<int>
     */
    private function ownHospitalIds(User $user, StatisticsFilter $filter): array
    {
        return match ($filter->scope) {
            StatisticsFilterScope::Hospital => null !== $filter->hospitalId && $this->hospitalAccess->canSelectHospitalScope($user, $filter->hospitalId)
                ? [$filter->hospitalId]
                : [],
            StatisticsFilterScope::MyHospitals => $this->hospitalAccess->canUseMyHospitalsScope($user)
                ? $this->hospitalAccess->accessibleHospitalIds($user)
                : [],
            default => [],
        };
    }

    /**
     * @return array<string, TranslatableInterface>
     */
    private function groupLabels(): array
    {
        if (null === $this->groupLabels) {
            $this->groupLabels = [];
            foreach ($this->factSources->all() as $source) {
                if ($source->pluginRecord || !isset($this->groupLabels[$source->pluginKey])) {
                    $this->groupLabels[$source->pluginKey] = $source->label;
                }
            }
        }

        return $this->groupLabels;
    }
}
