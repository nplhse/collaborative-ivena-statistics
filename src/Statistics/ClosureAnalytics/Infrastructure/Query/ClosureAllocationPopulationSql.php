<?php

declare(strict_types=1);

namespace App\Statistics\ClosureAnalytics\Infrastructure\Query;

/**
 * Closure Analytics counts the same allocations as every other statistics surface (#1790): those in
 * `allocation_stats_projection`. After deduplication both tables hold the same rows; they differ while the projection
 * of a new import is still being built, and then Closure Analytics would count allocations no other surface shows yet.
 *
 * The queries still read `allocation` for columns the projection does not carry (public ID, indication names), so
 * they restrict it with this condition.
 */
final class ClosureAllocationPopulationSql
{
    public static function inProjection(string $allocationAlias = 'a'): string
    {
        $column = '' === $allocationAlias ? 'id' : $allocationAlias.'.id';

        return sprintf('EXISTS (SELECT 1 FROM allocation_stats_projection pop WHERE pop.id = %s)', $column);
    }
}
