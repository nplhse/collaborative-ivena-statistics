<?php

declare(strict_types=1);

namespace App\Statistics\Application\Widget;

use App\Statistics\Application\CellSuppression\CellSuppressionReason;

final readonly class ReleasedDistribution implements ReleasedResultInterface
{
    /**
     * @param list<ReleasedDistributionRow> $rows
     * @param int                           $cases     all cases, including those of hidden rows
     * @param int                           $hospitals hospitals with cases
     */
    public function __construct(
        public array $rows,
        public int $cases,
        public int $hospitals,
    ) {
    }

    public function hasHiddenValues(): bool
    {
        return array_any($this->rows, static fn (ReleasedDistributionRow $row): bool => $row->hidden instanceof CellSuppressionReason);
    }
}
