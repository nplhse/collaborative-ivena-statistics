<?php

declare(strict_types=1);

namespace App\Statistics\Infrastructure\Query\Privacy;

use Doctrine\DBAL\Connection;

/**
 * The hospitals behind the cells of a single-row metrics query (#1858): the same count expressions, grouped by
 * hospital. A hash aggregate over the hospitals is cheaper than one DISTINCT aggregate per cell.
 */
final class HospitalBreakdown
{
    /**
     * @param array<string, string>                                                                                          $countExpressions cell key => SQL count expression, e.g. "COUNT(*) FILTER (WHERE is_cpr)"
     * @param string                                                                                                         $fromWhere        "FROM ... WHERE ..." of the metrics query
     * @param array<string, mixed>                                                                                           $params
     * @param array<string, \Doctrine\DBAL\ParameterType|\Doctrine\DBAL\ArrayParameterType|\Doctrine\DBAL\Types\Type|string> $types
     *
     * @return array<string, array<int, int>> cell key => hospital id => cases (hospitals without cases left out)
     */
    public static function fetch(Connection $connection, array $countExpressions, string $fromWhere, array $params = [], array $types = []): array
    {
        if ([] === $countExpressions) {
            return [];
        }

        $aliases = [];
        $selects = [];
        foreach (array_keys($countExpressions) as $index => $key) {
            $aliases['c'.$index] = $key;
            $selects[] = sprintf('(%s)::int AS c%d', $countExpressions[$key], $index);
        }

        /** @var list<array<string, int|string|null>> $rows */
        $rows = $connection->fetchAllAssociative(
            sprintf('SELECT hospital_id, %s %s GROUP BY hospital_id', implode(', ', $selects), $fromWhere),
            $params,
            $types,
        );

        $byCell = array_fill_keys(array_values($aliases), []);
        foreach ($rows as $row) {
            $hospitalId = (int) ($row['hospital_id'] ?? 0);
            foreach ($aliases as $alias => $key) {
                $cases = (int) ($row[$alias] ?? 0);
                if ($cases > 0) {
                    $byCell[$key][$hospitalId] = $cases;
                }
            }
        }

        return $byCell;
    }

    /**
     * @param array<string, array<int, int>> $breakdown
     *
     * @return array<string, list<int>>
     */
    public static function hospitalIds(array $breakdown): array
    {
        return array_map(
            static function (array $casesByHospital): array {
                $ids = array_keys($casesByHospital);
                sort($ids);

                return $ids;
            },
            $breakdown,
        );
    }
}
