<?php

declare(strict_types=1);

namespace App\Statistics\Application;

use App\Statistics\Application\CellSuppression\CellSuppressionContext;
use App\Statistics\Application\CellSuppression\CellSuppressionLabel;
use App\Statistics\Application\CellSuppression\CellSuppressionReason;
use App\Statistics\Application\Mapping\ClinicalIndicatorDefinitions;
use App\Statistics\Infrastructure\Query\Overview\Dto\OverviewDashboardMetricsResult;

final readonly class ClinicalFeaturesQuery
{
    public function __construct(
        private CellSuppressionLabel $cellSuppressionLabel,
    ) {
    }

    /**
     * @return list<array{labelTranslationKey: string, count: int, percent: float, suppressionLabel: ?string}>
     */
    public function fetchClinicalRows(OverviewDashboardMetricsResult $metrics, ?CellSuppressionContext $cells = null): array
    {
        $clinicalCounts = $metrics->clinicalCounts();
        $totalAllocationsFloat = (float) $metrics->scopedTotal;

        return $this->buildRows(
            ClinicalIndicatorDefinitions::forDimension(ClinicalIndicatorDefinitions::DIMENSION_FEATURES),
            $clinicalCounts,
            $totalAllocationsFloat,
            $metrics->scopedTotal,
            $cells,
        );
    }

    /**
     * @return list<array{labelTranslationKey: string, count: int, percent: float, suppressionLabel: ?string}>
     */
    public function fetchResourceRows(OverviewDashboardMetricsResult $metrics, ?CellSuppressionContext $cells = null): array
    {
        $resourceCounts = $metrics->resourceCounts();
        $totalAllocationsFloat = (float) $metrics->scopedTotal;

        return $this->buildRows(
            ClinicalIndicatorDefinitions::forDimension(ClinicalIndicatorDefinitions::DIMENSION_RESOURCES),
            $resourceCounts,
            $totalAllocationsFloat,
            $metrics->scopedTotal,
            $cells,
        );
    }

    /**
     * @param list<Mapping\ClinicalIndicatorDefinition> $definitions
     * @param array<string, int>                        $countsByOverviewKey
     *
     * @return list<array{labelTranslationKey: string, count: int, percent: float, suppressionLabel: ?string}>
     */
    private function buildRows(
        array $definitions,
        array $countsByOverviewKey,
        float $totalAllocationsFloat,
        int $scopedTotal,
        ?CellSuppressionContext $cells,
    ): array {
        $rows = [];
        foreach ($definitions as $definition) {
            $count = $countsByOverviewKey[$definition->overviewCountKey] ?? 0;
            // #1858: features overlap, so each one is a single cell.
            $hidden = $cells?->reason($definition->overviewCountKey, $count);
            $rows[] = $hidden instanceof CellSuppressionReason ? [
                'labelTranslationKey' => $definition->labelTranslationKey,
                'count' => 0,
                'percent' => 0.0,
                'suppressionLabel' => $this->cellSuppressionLabel->label($hidden),
            ] : [
                'labelTranslationKey' => $definition->labelTranslationKey,
                'count' => $count,
                'percent' => $scopedTotal > 0 ? round((float) $count / $totalAllocationsFloat * 100.0, 1) : 0.0,
                'suppressionLabel' => null,
            ];
        }

        return $rows;
    }
}
