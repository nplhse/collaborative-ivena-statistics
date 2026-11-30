<?php

declare(strict_types=1);

namespace App\Statistics\Infrastructure\Query\Privacy;

/**
 * The hospitals behind one aggregated cell, for {@see \App\Statistics\Application\CellSuppression\CellSuppression}
 * (#1858). Queries select them with {@see self::SQL} (DBAL) or DISTINCT_ID_LIST(p.hospitalId) (DQL).
 */
final class HospitalIdList
{
    public const string SQL = "STRING_AGG(DISTINCT hospital_id::text, ',')";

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

        sort($ids);

        return $ids;
    }
}
