<?php

declare(strict_types=1);

namespace App\Statistics\AnalysisExplorer\Application\PublicAnalysis;

use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisAxisRef;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDataSourceKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDimensionKey;
use App\Statistics\Domain\Entity\SavedExplorerView;

/**
 * Which saved views may appear on public pages (#1801, ADR 060). It reads the stored state, because loading the state for
 * a guest replaces what a guest may not use, for example the scope "my hospitals" by all allocations.
 */
final readonly class PublicAnalysisPolicy
{
    private const array SCOPE_GROUPS = ['public', 'state', 'dispatch_area', 'hospital_cohort'];

    private const array EXCLUDED_DIMENSIONS = [
        AnalysisDimensionKey::Hospital->value,
        AnalysisDimensionKey::State->value,
        AnalysisDimensionKey::DispatchArea->value,
    ];

    public function allows(SavedExplorerView $view): bool
    {
        if ($view->isSystem() || !$view->isPublic()) {
            return false;
        }

        $state = $view->getConfigJson();
        $query = $state['query'] ?? null;

        return \is_array($query)
            && AnalysisDataSourceKey::Allocations->value === ($state['dataSource'] ?? null)
            && \in_array($query['scope']['group'] ?? null, self::SCOPE_GROUPS, true)
            && $this->allowsAxis($query['rows'] ?? null)
            && (null === ($query['columns'] ?? null) || $this->allowsAxis($query['columns']))
            && [] === ($query['filters'] ?? [])
            && [] === ($query['referenceHospitals'] ?? [])
            && null === ($query['measure'] ?? null);
    }

    private function allowsAxis(mixed $axis): bool
    {
        $dimension = \is_array($axis) ? ($axis['dimension'] ?? null) : null;

        return \is_string($dimension)
            && !AnalysisAxisRef::isPluginKey($dimension)
            && !\in_array($dimension, self::EXCLUDED_DIMENSIONS, true);
    }
}
