<?php

declare(strict_types=1);

namespace App\Statistics\ClosedDepartmentAssignments\Application\DTO;

final readonly class ClosedDepartmentTimeSeries
{
    /**
     * @param list<string>      $labels
     * @param list<int|null>    $counts           null for a hidden point (#1858)
     * @param list<?float>      $shares
     * @param list<string|null> $suppressedLabels text of each hidden point
     * @param list<string>      $levels           data level of each point (#2997), empty when unknown
     */
    public function __construct(
        public array $labels,
        public array $counts,
        public array $shares,
        public array $suppressedLabels = [],
        public array $levels = [],
    ) {
    }

    public function isEmpty(): bool
    {
        return [] === $this->labels;
    }
}
