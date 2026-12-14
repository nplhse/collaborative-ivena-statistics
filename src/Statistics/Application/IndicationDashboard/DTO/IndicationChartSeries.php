<?php

declare(strict_types=1);

namespace App\Statistics\Application\IndicationDashboard\DTO;

final readonly class IndicationChartSeries
{
    /**
     * @param list<string>      $labels
     * @param list<int|null>    $values           null for a hidden point (#1858)
     * @param list<string|null> $suppressedLabels text of each hidden point, null for shown ones
     */
    public function __construct(
        public array $labels,
        public array $values,
        public array $suppressedLabels = [],
    ) {
    }
}
