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
        $hospitals = str_replace('hospital_id', 'b.hospital_id', HospitalIdList::SQL);

        $sql = <<<SQL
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
(
    SELECT :dim_speciality AS dimension, COALESCE(s.name, 'Unknown') AS label, COUNT(*)::int AS cnt, {$hospitals} AS hospitals
    FROM base b
    LEFT JOIN speciality s ON s.id = b.speciality_id
    GROUP BY s.name
    ORDER BY 3 DESC
    LIMIT {$limitPerDimension}
)
UNION ALL
(
    SELECT :dim_department, COALESCE(d.name, 'Unknown'), COUNT(*)::int, {$hospitals}
    FROM base b
    LEFT JOIN department d ON d.id = b.department_id
    GROUP BY d.name
    ORDER BY 3 DESC
    LIMIT {$limitPerDimension}
)
UNION ALL
(
    SELECT :dim_assignment, COALESCE(a.name, 'Unknown'), COUNT(*)::int, {$hospitals}
    FROM base b
    LEFT JOIN assignment a ON a.id = b.assignment_id
    GROUP BY a.name
    ORDER BY 3 DESC
    LIMIT {$limitPerDimension}
)
UNION ALL
(
    SELECT :dim_occasion, COALESCE(o.name, 'Unknown'), COUNT(*)::int, {$hospitals}
    FROM base b
    LEFT JOIN occasion o ON o.id = b.occasion_id
    GROUP BY o.name
    ORDER BY 3 DESC
    LIMIT {$limitPerDimension}
)
UNION ALL
(
    SELECT :dim_infection, COALESCE(i.name, 'Unknown'), COUNT(*)::int, {$hospitals}
    FROM base b
    INNER JOIN infection i ON i.id = b.infection_id
    GROUP BY i.name
    ORDER BY 3 DESC
    LIMIT {$limitPerDimension}
)
UNION ALL
(
    SELECT :dim_infection, :presence_total, COUNT(*)::int, NULL
    FROM base b
    WHERE b.infection_id IS NOT NULL
)
UNION ALL
(
    SELECT :dim_secondary, COALESCE(n.name, 'Unknown'), COUNT(*)::int, {$hospitals}
    FROM base b
    INNER JOIN indication_normalized n ON n.id = b.secondary_indication_normalized_id
    GROUP BY n.name
    ORDER BY 3 DESC
    LIMIT {$limitPerDimension}
)
UNION ALL
(
    SELECT :dim_secondary, :presence_total, COUNT(*)::int, NULL
    FROM base b
    WHERE b.secondary_indication_normalized_id IS NOT NULL
)
SQL;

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
