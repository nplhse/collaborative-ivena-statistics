<?php

declare(strict_types=1);

namespace App\Statistics\ClosedDepartmentAssignments\Application\DTO;

final readonly class ClosedDepartmentKpiSet
{
    public function __construct(
        public int $closedCount,
        public int $totalCount,
        public ?float $sharePercent,
        public int $departmentCount,
        public int $totalDepartmentCount,
        public ?float $meanTransportMinutes,
        /** Texts shown instead of hidden counts (#1858); a hidden closed count hides its share and departments. */
        public ?string $closedCountSuppressionLabel = null,
        public ?string $totalCountSuppressionLabel = null,
        /** The mean transport time's text when its values fail the cell rule, and its number of values (#2869). */
        public ?string $meanTransportSuppressionLabel = null,
        public ?int $meanTransportObservations = null,
    ) {
    }
}
