<?php

declare(strict_types=1);

namespace App\Statistics\Infrastructure\Query\Privacy;

/**
 * One UNION ALL branch of a slice query ("slice" CTE with a hospital_id column): kind, three text dimensions, count
 * and, for the small-cell rule (#1858), the hospitals behind each group. With hospitals, the group is formed per
 * hospital first, so the ids need no DISTINCT sort; without them the branch costs what it did before.
 */
final class SliceBranchSql
{
    /**
     * @param array<string, string>                    $columns    group column alias => SQL expression over the slice
     * @param array{0: string, 1?: string, 2?: string} $dimensions dim1–dim3 as text SQL over the column aliases
     * @param string|null                              $condition  extra WHERE condition on the slice
     */
    public static function sql(string $kind, array $columns, array $dimensions, bool $withHospitals, ?string $condition = null): string
    {
        $where = null === $condition ? '' : ' WHERE '.$condition;
        $inner = implode(', ', array_map(
            static fn (string $alias, string $expression): string => sprintf('%s AS %s', $expression, $alias),
            array_keys($columns),
            $columns,
        ));
        $groupBy = implode(', ', array_keys($columns));
        $dims = sprintf('%s AS dim1, %s AS dim2, %s AS dim3', $dimensions[0], $dimensions[1] ?? 'NULL::text', $dimensions[2] ?? 'NULL::text');

        if (!$withHospitals) {
            return sprintf(
                "SELECT '%s' AS slice_kind, %s, COUNT(*)::int AS count, NULL::text AS hospitals\nFROM (SELECT %s FROM slice%s) g\nGROUP BY %s",
                $kind,
                $dims,
                $inner,
                $where,
                $groupBy,
            );
        }

        return sprintf(
            "SELECT '%s' AS slice_kind, %s, SUM(n)::int AS count, STRING_AGG(hospital_id::text, ',') AS hospitals\nFROM (SELECT %s, hospital_id, COUNT(*) AS n FROM slice%s GROUP BY %s, hospital_id) g\nGROUP BY %s",
            $kind,
            $dims,
            $inner,
            $where,
            $groupBy,
            $groupBy,
        );
    }
}
