<?php

declare(strict_types=1);

namespace App\Statistics\AnalysisExplorer\Application\DTO;

final readonly class ExplorerResultsTableRow
{
    /**
     * @param array<string, int|float|null>            $seriesValues
     * @param array<string, string|ExplorerValueState> $formattedSeriesValues
     * @param array<string, string|ExplorerValueState> $formattedMetricValues
     * @param array<string, int|float|string|null>     $metricValues
     * @param array<string, string|ExplorerValueState> $formattedMetricPercentValues
     * @param array<string, string|ExplorerValueState> $formattedSeriesPercentValues
     * @param array<string, string|ExplorerValueState> $formattedSeriesTotalPercentValues
     * @param string|null                              $sortValue                         order of the row label when it differs from the text, for a period or a hospital size
     */
    public function __construct(
        public string $bucketLabel,
        public array $formattedMetricValues = [],
        public array $seriesValues = [],
        public array $formattedSeriesValues = [],
        public string|ExplorerValueState $formattedRowTotal = '0',
        public float $rowTotal = 0.0,
        public string $metricSubRowLabel = '',
        public array $metricValues = [],
        public array $formattedMetricPercentValues = [],
        public array $formattedSeriesPercentValues = [],
        public string|ExplorerValueState $formattedRowTotalPercent = '',
        public array $formattedSeriesTotalPercentValues = [],
        public bool $incomplete = false,
        public ?string $sortValue = null,
    ) {
    }
}
