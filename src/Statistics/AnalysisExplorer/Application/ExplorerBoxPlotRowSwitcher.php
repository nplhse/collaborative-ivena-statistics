<?php

declare(strict_types=1);

namespace App\Statistics\AnalysisExplorer\Application;

use App\Statistics\AnalysisExplorer\Domain\AnalysisViewConfig;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDimensionGrain;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDimensionKey;
use App\User\Domain\Entity\User;

/**
 * A box plot cannot have time in the rows. When the user picks one in a view with time rows, the rows switch to the
 * column dimension, or to the urgency when there is no column (#3010).
 */
final readonly class ExplorerBoxPlotRowSwitcher
{
    public function __construct(
        private DataSourceCapabilitiesRegistry $capabilitiesRegistry,
    ) {
    }

    /**
     * @param array<string, mixed> $submitted the submitted values of the edit form
     *
     * @return array<string, mixed>|null the values with the new rows, null when the rows stay
     */
    public function switchRows(array $submitted, AnalysisViewConfig $applied, ?User $user): ?array
    {
        // With other rows in the applied view the user picked the time rows, not the box plot.
        if (!$applied->rowAxis->isTemporalPrimary()
            || AnalysisDimensionKey::Time->value !== ($submitted['rowDimension'] ?? null)
            || !\is_string($submitted['metric'] ?? null)) {
            return null;
        }

        $metric = $this->capabilitiesRegistry
            ->capabilitiesFor($applied->dataSourceKey, $user, $applied->statisticsFilter)
            ->metricForChoice($submitted['metric']);
        if (true !== $metric?->isDistributionProfile()) {
            return null;
        }

        $column = $submitted['columnDimension'] ?? null;

        return [
            ...$submitted,
            'rowDimension' => \is_string($column) && '' !== $column ? $column : AnalysisDimensionKey::Urgency->value,
            'rowGrain' => AnalysisDimensionGrain::Total->value,
            'columnDimension' => '',
            'columnGrain' => '',
        ];
    }
}
