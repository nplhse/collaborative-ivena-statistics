<?php

declare(strict_types=1);

namespace App\Statistics\Application\IndicationDashboard\DTO;

use App\Statistics\Application\TimeSeries\TimeSeriesDataLevel;

final readonly class IndicationChartSeries
{
    /**
     * @param list<string>      $labels
     * @param list<int|null>    $values           null for a hidden point (#1858)
     * @param list<string|null> $suppressedLabels text of each hidden point, null for shown ones
     * @param list<string>      $levels           data level of each point ({@see TimeSeriesDataLevel}), empty when unknown
     */
    public function __construct(
        public array $labels,
        public array $values,
        public array $suppressedLabels = [],
        public array $levels = [],
    ) {
    }
}
