<?php

declare(strict_types=1);

namespace App\Statistics\AnalysisExplorer\Application\DTO;

use App\Statistics\AnalysisExplorer\Domain\Enum\TableLayout;

final readonly class ExplorerResultsTableViewModel
{
    /** Up to this number of columns, a table fits on A4 in portrait format (#3148). */
    private const int MAX_COLUMNS_PORTRAIT = 8;

    /** Up to this number of columns, a table fits on A4 in landscape format: a label, 24 hours and the total. */
    private const int MAX_COLUMNS_LANDSCAPE = 26;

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

    /** Printed in landscape format, with smaller text and short forms of the texts for hidden values. */
    public function isPrintedInLandscape(): bool
    {
        return $this->hasData() && $this->columnCount() > self::MAX_COLUMNS_PORTRAIT;
    }

    /** Columns can be missing on paper: the printout says so. */
    public function mayExceedPaper(): bool
    {
        return $this->hasData() && $this->columnCount() > self::MAX_COLUMNS_LANDSCAPE;
    }

    public function isClientSortable(): bool
    {
        return $this->hasData() && !$this->hasMetricSubRows;
    }
}
