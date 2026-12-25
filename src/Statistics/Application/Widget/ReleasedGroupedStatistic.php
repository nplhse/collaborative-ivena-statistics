<?php

declare(strict_types=1);

namespace App\Statistics\Application\Widget;

use App\Statistics\Application\CellSuppression\CellSuppressionReason;

final readonly class ReleasedGroupedStatistic implements ReleasedResultInterface
{
    /**
     * @param list<ReleasedStatisticGroup> $groups
     * @param int                          $observations all observations, including those of hidden groups
     * @param int                          $hospitals    hospitals with observations
     */
    public function __construct(
        public array $groups,
        public int $observations,
        public int $hospitals,
    ) {
    }

    public function hasHiddenValues(): bool
    {
        return array_any($this->groups, static fn (ReleasedStatisticGroup $group): bool => $group->hidden instanceof CellSuppressionReason);
    }
}
