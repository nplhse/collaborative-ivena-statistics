<?php

declare(strict_types=1);

namespace App\Statistics\Infrastructure\Query\Privacy;

use App\Statistics\Application\Mapping\AllocationStatsGenderProjectionCode;
use App\Statistics\Application\Mapping\StatisticsAgeGroupBucketSql;
use App\Statistics\Application\Mapping\StatisticsTransportTimeBucketSql;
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
     * Hospitals behind grouped rows, keyed "<dimension>.<key>". Each group is formed per hospital first, so no
     * DISTINCT sort is needed.
     *
     * @param array<string, array{string, string|null}>                                                                      $branches dimension => [key expression, condition]
     * @param array<string, mixed>                                                                                           $params
     * @param array<string, \Doctrine\DBAL\ParameterType|\Doctrine\DBAL\ArrayParameterType|\Doctrine\DBAL\Types\Type|string> $types
     *
     * @return array{array<string, list<int>>, array<string, list<int>>}
     */
    public static function distribution(Connection $connection, array $branches, string $predA, string $predB, array $params, array $types): array
    {
        $selects = [];
        foreach ($branches as $dimension => [$keyExpression, $condition]) {
            $selects[] = sprintf(
                "SELECT '%s' AS dimension, k AS bucket_key,
    STRING_AGG(h::text, ',') FILTER (WHERE a > 0) AS side_a_hospitals,
    STRING_AGG(h::text, ',') FILTER (WHERE b > 0) AS side_b_hospitals
FROM (
    SELECT %s AS k, hospital_id AS h, COUNT(*) FILTER (WHERE is_side_a) AS a, COUNT(*) FILTER (WHERE is_side_b) AS b
    FROM scoped%s GROUP BY 1, 2
) g
GROUP BY k",
                $dimension,
                $keyExpression,
                null === $condition ? '' : ' WHERE '.$condition,
            );
        }

        $sql = sprintf(
            'WITH scoped AS (
    SELECT *, (%s) AS is_side_a, (%s) AS is_side_b
    FROM allocation_stats_projection
    WHERE (%s OR %s)
)
%s',
            $predA,
            $predB,
            $predA,
            $predB,
            implode("\nUNION ALL\n", $selects),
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
