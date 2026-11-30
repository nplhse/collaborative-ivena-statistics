<?php

declare(strict_types=1);

namespace App\Statistics\Infrastructure\Query\Privacy;

/**
 * The hospitals behind one aggregated cell, for {@see \App\Statistics\Application\CellSuppression\CellSuppression}
 * (#1858). Queries group by hospital first and aggregate the ids without DISTINCT: a DISTINCT aggregate sorts every
 * row and costs seconds on the whole projection.
 */
final class HospitalIdList
{
    /**
     * @return list<int>
     */
    public static function parse(mixed $aggregate): array
    {
        if (!\is_string($aggregate) || '' === $aggregate) {
            return [];
        }

        $ids = [];
        foreach (explode(',', $aggregate) as $id) {
            if (ctype_digit($id)) {
                $ids[] = (int) $id;
            }
        }

        $ids = array_values(array_unique($ids));
        sort($ids);

        return $ids;
    }
}
