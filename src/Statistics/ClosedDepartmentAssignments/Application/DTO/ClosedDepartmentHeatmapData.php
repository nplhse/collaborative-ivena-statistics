<?php

declare(strict_types=1);

namespace App\Statistics\ClosedDepartmentAssignments\Application\DTO;

final readonly class ClosedDepartmentHeatmapData
{
    /**
     * @param list<string>            $rowLabels        Mon–Sun
     * @param list<string>            $columnLabels     12 two-hour slots 00–02 … 22–24
     * @param list<list<int|null>>    $matrix           [weekdayIndex][twoHourSlot], null for a hidden cell (#1858)
     * @param list<list<string|null>> $suppressedLabels text of each hidden cell, same shape (empty: none)
     */
    public function __construct(
        public array $rowLabels,
        public array $columnLabels,
        public array $matrix,
        public int $maxCount,
        public array $suppressedLabels = [],
    ) {
    }

    public function isEmpty(): bool
    {
        return 0 === $this->maxCount;
    }
}
