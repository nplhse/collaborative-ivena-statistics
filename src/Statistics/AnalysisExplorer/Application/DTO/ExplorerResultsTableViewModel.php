<?php

declare(strict_types=1);

namespace App\Statistics\AnalysisExplorer\Application\DTO;

use App\Statistics\AnalysisExplorer\Domain\Enum\TableLayout;

final readonly class ExplorerResultsTableViewModel
{
    /**
     * @param list<ExplorerResultsTableMetricColumn>   $metricColumns
     * @param list<ExplorerResultsTableRow>            $rows
     * @param array<string, string|ExplorerValueState> $formattedTotals
     * @param list<string>                             $seriesLabels
     * @param array<string, string|ExplorerValueState> $formattedSeriesTotals
     * @param array<string, string|ExplorerValueState> $formattedSeriesFooterPercentValues
     * @param array<string, string|ExplorerValueState> $formattedTotalsPercentValues
     */
    public function __construct(
        public string $primaryDimensionLabel,
        public array $metricColumns,
        public array $rows,
        public array $formattedTotals,
        public bool $hasSeries = false,
        public array $seriesLabels = [],
        public array $formattedSeriesTotals = [],
        public string|ExplorerValueState $formattedGrandTotal = '0',
        public TableLayout $tableLayout = TableLayout::Flat,
        public string $rowAxisLabel = '',
        public string $columnAxisLabel = '',
        public bool $hasMetricSubRows = false,
        public bool $showPercentOfTotal = false,
        public array $formattedSeriesFooterPercentValues = [],
        public string $formattedGrandTotalPercent = '',
        public array $formattedTotalsPercentValues = [],
        public string $footerRowLabel = '',
        /** Some cells show a text instead of a number (#1859): the table explains the texts below. */
        public bool $hasSuppressedCells = false,
        /** The rows add up the same period of several years (#2997). */
        public bool $seasonal = false,
    ) {
    }

    public function hasData(): bool
    {
        return [] !== $this->rows;
    }

    public function columnCount(): int
    {
        if ($this->hasMetricSubRows) {
            return 2 + \count($this->seriesLabels);
        }

        if ($this->hasSeries) {
            return \count($this->seriesLabels) + 2;
        }

        return 1 + \count($this->metricColumns);
    }

    public function isClientSortable(): bool
    {
        return $this->hasData() && !$this->hasMetricSubRows;
    }
}
