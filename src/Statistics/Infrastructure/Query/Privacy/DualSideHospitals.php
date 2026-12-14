<?php

declare(strict_types=1);

namespace App\Statistics\Infrastructure\Query\Privacy;

use App\Statistics\Application\Mapping\AllocationStatsGenderProjectionCode;
use App\Statistics\Application\Mapping\StatisticsAgeGroupBucketSql;
use App\Statistics\Application\Mapping\StatisticsTransportTimeBucketSql;
use App\Statistics\Infrastructure\Query\GroupingSetMask;
use Doctrine\DBAL\Connection;

/**
 * The hospitals behind the cells of a two-sided comparison (#1858): each side is a predicate on the projection,
 * the result holds one hospital map per side. Read only for restricted viewers.
 */
final class DualSideHospitals
{
    /**
     * Hospitals behind single-row counts, by count alias.
     *
     * @param array<string, string>                                                                                          $conditions alias => condition
     * @param array<string, mixed>                                                                                           $params
     * @param array<string, \Doctrine\DBAL\ParameterType|\Doctrine\DBAL\ArrayParameterType|\Doctrine\DBAL\Types\Type|string> $types
     *
     * @return array{array<string, list<int>>, array<string, list<int>>}
     */
    public static function core(Connection $connection, array $conditions, string $predA, string $predB, array $params, array $types): array
    {
        $expressions = [];
        foreach ($conditions as $alias => $condition) {
            $expressions['a|'.$alias] = sprintf('COUNT(*) FILTER (WHERE %s AND %s)', $condition, $predA);
            $expressions['b|'.$alias] = sprintf('COUNT(*) FILTER (WHERE %s AND %s)', $condition, $predB);
        }

        $hospitals = HospitalBreakdown::hospitalIds(HospitalBreakdown::fetch(
            $connection,
            $expressions,
            sprintf('FROM allocation_stats_projection WHERE (%s OR %s)', $predA, $predB),
            $params,
            $types,
        ));

        $sideA = [];
        $sideB = [];
        foreach ($hospitals as $key => $ids) {
            $alias = substr($key, 2);
            if (str_starts_with($key, 'a|')) {
                $sideA[$alias] = $ids;
            } else {
                $sideB[$alias] = $ids;
            }
        }

        return [$sideA, $sideB];
    }

    /**
     * Branches shared by the comparison pages: gender, age group, transport time and type, day time and shift buckets
     * and the two weekday heatmaps (key "<weekday>.<bucket code>").
     *
     * @return array<string, array{string, string|null}> dimension => [key expression, condition]
     */
    public static function standardBranches(): array
    {
        $maleCode = AllocationStatsGenderProjectionCode::Male->value;
        $femaleCode = AllocationStatsGenderProjectionCode::Female->value;
        $otherCode = AllocationStatsGenderProjectionCode::Other->value;

        return [
            'gender' => ["CASE gender_code WHEN {$maleCode} THEN 'male' WHEN {$femaleCode} THEN 'female' WHEN {$otherCode} THEN 'other' ELSE 'unknown' END", null],
            'age_group' => [StatisticsAgeGroupBucketSql::CASE_EXPRESSION, null],
            'transport_time' => [StatisticsTransportTimeBucketSql::CASE_EXPRESSION, null],
            'transport_type' => ['transport_type_code::text', 'transport_type_code IS NOT NULL'],
            'day_time_bucket' => ['day_time_bucket_code::text', 'day_time_bucket_code IS NOT NULL'],
            'shift_bucket' => ['shift_bucket_code::text', 'shift_bucket_code IS NOT NULL'],
            'day_time_heatmap' => ["created_weekday::text || '.' || day_time_bucket_code::text", null],
            'shift_heatmap' => ["created_weekday::text || '.' || shift_bucket_code::text", null],
        ];
    }

    /**
     * Hospitals behind grouped rows, keyed "<dimension>.<key>". One pass over the projection (#2316): every branch is
     * one grouping set of hospital and key, so the cells are counted per hospital first and no DISTINCT sort is
     * needed. A row outside a branch's condition, or with a NULL key, belongs to no cell of that branch.
     *
     * @param array<string, array{string, string|null}>                                                                      $branches dimension => [key expression, condition]
     * @param array<string, mixed>                                                                                           $params
     * @param array<string, \Doctrine\DBAL\ParameterType|\Doctrine\DBAL\ArrayParameterType|\Doctrine\DBAL\Types\Type|string> $types
     *
     * @return array{array<string, list<int>>, array<string, list<int>>}
     */
    public static function distribution(Connection $connection, array $branches, string $predA, string $predB, array $params, array $types): array
    {
        if ([] === $branches) {
            return [[], []];
        }

        $keys = [];
        $keyColumns = [];
        foreach (array_values($branches) as $index => [$keyExpression, $condition]) {
            $column = 'k'.$index;
            $keys[] = $column;
            $keyColumns[] = sprintf(
                '(%s)::text AS %s',
                null === $condition ? $keyExpression : sprintf('CASE WHEN %s THEN %s END', $condition, $keyExpression),
                $column,
            );
        }

        $cells = [];
        foreach (array_keys($branches) as $index => $dimension) {
            $cells[] = sprintf(
                "SELECT '%s' AS dimension, k%d AS bucket_key, h, a, b FROM grouped WHERE grouping_set = %d",
                $dimension,
                $index,
                GroupingSetMask::of($keys, ['k'.$index]),
            );
        }

        $keyList = implode(', ', $keys);
        $sql = sprintf(
            'WITH keyed AS (
    SELECT hospital_id AS h, (%s) AS is_side_a, (%s) AS is_side_b,
        %s
    FROM allocation_stats_projection
    WHERE (%s OR %s)
),
grouped AS (
    SELECT GROUPING(%s) AS grouping_set, h, %s,
        COUNT(*) FILTER (WHERE is_side_a) AS a, COUNT(*) FILTER (WHERE is_side_b) AS b
    FROM keyed
    GROUP BY GROUPING SETS (%s)
),
cells AS (
%s
)
SELECT dimension, bucket_key,
    STRING_AGG(h::text, \',\') FILTER (WHERE a > 0) AS side_a_hospitals,
    STRING_AGG(h::text, \',\') FILTER (WHERE b > 0) AS side_b_hospitals
FROM cells
GROUP BY dimension, bucket_key',
            $predA,
            $predB,
            implode(",\n        ", $keyColumns),
            $predA,
            $predB,
            $keyList,
            $keyList,
            implode(', ', array_map(static fn (string $key): string => '(h, '.$key.')', $keys)),
            implode("\nUNION ALL\n", $cells),
        );

        /** @var list<array{dimension: string, bucket_key: ?string, side_a_hospitals: ?string, side_b_hospitals: ?string}> $rows */
        $rows = $connection->fetchAllAssociative($sql, $params, $types);

        $sideA = [];
        $sideB = [];
        foreach ($rows as $row) {
            if (null === $row['bucket_key'] || '' === $row['bucket_key']) {
                continue;
            }
            $key = $row['dimension'].'.'.$row['bucket_key'];
            $sideA[$key] = HospitalIdList::parse($row['side_a_hospitals']);
            $sideB[$key] = HospitalIdList::parse($row['side_b_hospitals']);
        }

        return [$sideA, $sideB];
    }
}
