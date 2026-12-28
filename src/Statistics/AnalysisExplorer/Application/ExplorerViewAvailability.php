<?php

declare(strict_types=1);

namespace App\Statistics\AnalysisExplorer\Application;

use App\Statistics\AnalysisExplorer\Domain\AnalysisViewConfig;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisAxisRef;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisMetricKey;
use App\User\Domain\Entity\User;

/**
 * Whether the viewer can use the axes and the plugin measure of a configuration (ADR 059). Ask before the
 * configuration is normalized, because the normalizer replaces what is not available.
 */
final readonly class ExplorerViewAvailability
{
    public function __construct(
        private DataSourceCapabilitiesRegistry $capabilitiesRegistry,
    ) {
    }

    /**
     * The mapper replaces an unavailable measure by the default metric, so the measure comes from the state.
     *
     * @param array<string, mixed> $state the state the configuration was read from
     */
    public function isAvailable(AnalysisViewConfig $config, array $state, ?User $user): bool
    {
        $capabilities = $this->capabilitiesRegistry->capabilitiesFor($config->dataSourceKey, $user, $config->statisticsFilter);
        if (!$capabilities->supportsAxis($config->rowAxis)
            || ($config->columnAxis instanceof AnalysisAxisRef && !$capabilities->supportsAxis($config->columnAxis))) {
            return false;
        }

        return AnalysisMetricKey::MeasureDistribution->value !== ($state['query']['visualMetric'] ?? null)
            || $capabilities->supportsMeasure($state['query']['measure'] ?? null);
    }
}
