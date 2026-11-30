<?php

declare(strict_types=1);

namespace App\Statistics\Infrastructure\Query\Overview;

use App\Statistics\Infrastructure\Query\Privacy\HospitalIdList;
use Doctrine\DBAL\Connection;

final readonly class OverviewTopEntitiesBatchQuery
{
    public const string DIMENSION_SPECIALITY = 'speciality';
    public const string DIMENSION_DEPARTMENT = 'department';
    public const string DIMENSION_ASSIGNMENT = 'assignment';
    public const string DIMENSION_OCCASION = 'occasion';
    public const string DIMENSION_INFECTION = 'infection';
    public const string DIMENSION_SECONDARY_DIAGNOSIS = 'secondary_diagnosis';

    public const string PRESENCE_TOTAL_LABEL = '__presence_total__';

    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * @return array<string, list<array{label: string, count: int, hospitalIds: list<int>}>>
     */
    public function __invoke(OverviewQueryCriteria $criteria, int $limitPerDimension): array
    {
        if ($criteria->hasEmptyHospitalScope()) {
            return $this->emptyResult();
        }

        [$where, $params] = OverviewProjectionSqlFilter::buildWhereClause($criteria);
        $dimension = static fn (string $dimensionParam, string $column, string $table, string $join): string => <<<SQL
(
    SELECT :{$dimensionParam} AS dimension, COALESCE(e.name, 'Unknown') AS label, SUM(g.n)::int AS cnt, STRING_AGG(g.hospital_id::text, ',') AS hospitals
    FROM (SELECT {$column} AS id, hospital_id, COUNT(*) AS n FROM base GROUP BY 1, 2) g
    {$join} JOIN {$table} e ON e.id = g.id
    GROUP BY e.name
    ORDER BY 3 DESC
    LIMIT {$limitPerDimension}
)
SQL;

        // Grouped by hospital first, so the hospitals behind each row (#1858) cost no DISTINCT sort.
        $sql = implode("\nUNION ALL\n", [
            <<<SQL
WITH base AS (
    SELECT
        hospital_id,
        speciality_id,
        department_id,
        assignment_id,
        occasion_id,
        infection_id,
        secondary_indication_normalized_id
    FROM allocation_stats_projection
    WHERE {$where}
)
SQL."\n".$dimension('dim_speciality', 'speciality_id', 'speciality', 'LEFT'),
            $dimension('dim_department', 'department_id', 'department', 'LEFT'),
            $dimension('dim_assignment', 'assignment_id', 'assignment', 'LEFT'),
            $dimension('dim_occasion', 'occasion_id', 'occasion', 'LEFT'),
            $dimension('dim_infection', 'infection_id', 'infection', 'INNER'),
            '(SELECT :dim_infection, :presence_total, COUNT(*)::int, NULL FROM base WHERE infection_id IS NOT NULL)',
            $dimension('dim_secondary', 'secondary_indication_normalized_id', 'indication_normalized', 'INNER'),
            '(SELECT :dim_secondary, :presence_total, COUNT(*)::int, NULL FROM base WHERE secondary_indication_normalized_id IS NOT NULL)',
        ]);

        $params['dim_speciality'] = self::DIMENSION_SPECIALITY;
        $params['dim_department'] = self::DIMENSION_DEPARTMENT;
        $params['dim_assignment'] = self::DIMENSION_ASSIGNMENT;
        $params['dim_occasion'] = self::DIMENSION_OCCASION;
        $params['dim_infection'] = self::DIMENSION_INFECTION;
        $params['dim_secondary'] = self::DIMENSION_SECONDARY_DIAGNOSIS;
        $params['presence_total'] = self::PRESENCE_TOTAL_LABEL;

        /** @var list<array{dimension: string, label: string, cnt: int|string, hospitals: ?string}> $rows */
        $rows = $this->connection->fetchAllAssociative($sql, $params);

        $result = $this->emptyResult();
        foreach ($rows as $row) {
            $dimension = $row['dimension'];
            $result[$dimension][] = [
                'label' => $row['label'],
                'count' => (int) $row['cnt'],
                'hospitalIds' => HospitalIdList::parse($row['hospitals'] ?? null),
            ];
        }

        return $result;
    }

    /**
     * @return array<string, list<array{label: string, count: int, hospitalIds: list<int>}>>
     */
    private function emptyResult(): array
    {
        return [
            self::DIMENSION_SPECIALITY => [],
            self::DIMENSION_DEPARTMENT => [],
            self::DIMENSION_ASSIGNMENT => [],
            self::DIMENSION_OCCASION => [],
            self::DIMENSION_INFECTION => [],
            self::DIMENSION_SECONDARY_DIAGNOSIS => [],
        ];
    }
}
