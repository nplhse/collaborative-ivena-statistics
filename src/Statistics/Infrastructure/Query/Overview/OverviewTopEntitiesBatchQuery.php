<?php

declare(strict_types=1);

namespace App\Statistics\Infrastructure\Query\Overview;

use App\Statistics\Application\DTO\StatisticsDrawerFilter;
use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Infrastructure\Query\Privacy\HospitalIdList;
use App\Statistics\Infrastructure\Query\ProjectionResultCache;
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

    /** The catalogues the names come from; a renamed entry makes new cache keys. */
    private const array NAME_TABLES = ['speciality', 'department', 'assignment', 'occasion', 'infection', 'indication_normalized'];

    public function __construct(
        private Connection $connection,
        private ProjectionResultCache $cache,
    ) {
    }

    /**
     * Cached until the projection or a catalogue changes (#3205); the period is keyed by its first and last
     * projection row.
     *
     * @return array<string, list<array{label: string, count: int, hospitalIds: list<int>}>>
     */
    public function __invoke(OverviewQueryCriteria $criteria, int $limitPerDimension): array
    {
        if ($criteria->hasEmptyHospitalScope()) {
            return $this->emptyResult();
        }

        return $this->cache->get(
            'overview_top_entities',
            $this->compute(...),
            [
                new StatisticsPeriodBounds($criteria->from, $criteria->toExclusive),
                $criteria->hospitalIds,
                $criteria->dispatchAreaId,
                $criteria->drawerFilter,
                $limitPerDimension,
            ],
            self::NAME_TABLES,
        );
    }

    /**
     * @param list<int>|null $hospitalIds
     *
     * @return array<string, list<array{label: string, count: int, hospitalIds: list<int>}>>
     */
    private function compute(StatisticsPeriodBounds $period, ?array $hospitalIds, ?int $dispatchAreaId, ?StatisticsDrawerFilter $drawerFilter, int $limitPerDimension): array
    {
        $criteria = OverviewQueryCriteria::fromPeriodBounds($period, $hospitalIds, $dispatchAreaId, drawerFilter: $drawerFilter);
        [$where, $params] = OverviewProjectionSqlFilter::buildWhereClause($criteria);
        // #1789: one row per catalogue entry (grouped by ID, like Top Lists and Explorer), not per name; rows without
        // an entry stay one "Unknown" row. Only indications have a code, used to tell equal names apart.
        $dimension = static fn (string $dimensionParam, string $column, string $table, string $join, string $code = 'NULL::int'): string => <<<SQL
(
    SELECT :{$dimensionParam} AS dimension, COALESCE(e.name, 'Unknown') AS label, {$code} AS code, SUM(g.n)::int AS cnt, STRING_AGG(g.hospital_id::text, ',') AS hospitals
    FROM (SELECT {$column} AS id, hospital_id, COUNT(*) AS n FROM base GROUP BY 1, 2) g
    {$join} JOIN {$table} e ON e.id = g.id
    GROUP BY g.id, e.name, 3
    ORDER BY 4 DESC, e.name, g.id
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
            '(SELECT :dim_infection, :presence_total, NULL::int, COUNT(*)::int, NULL FROM base WHERE infection_id IS NOT NULL)',
            $dimension('dim_secondary', 'secondary_indication_normalized_id', 'indication_normalized', 'INNER', 'e.code'),
            '(SELECT :dim_secondary, :presence_total, NULL::int, COUNT(*)::int, NULL FROM base WHERE secondary_indication_normalized_id IS NOT NULL)',
        ]);

        $params['dim_speciality'] = self::DIMENSION_SPECIALITY;
        $params['dim_department'] = self::DIMENSION_DEPARTMENT;
        $params['dim_assignment'] = self::DIMENSION_ASSIGNMENT;
        $params['dim_occasion'] = self::DIMENSION_OCCASION;
        $params['dim_infection'] = self::DIMENSION_INFECTION;
        $params['dim_secondary'] = self::DIMENSION_SECONDARY_DIAGNOSIS;
        $params['presence_total'] = self::PRESENCE_TOTAL_LABEL;

        /** @var list<array{dimension: string, label: string, code: int|string|null, cnt: int|string, hospitals: ?string}> $rows */
        $rows = $this->connection->fetchAllAssociative($sql, $params);

        $labelCounts = [];
        foreach ($rows as $row) {
            $labelCounts[$row['dimension']][$row['label']] = ($labelCounts[$row['dimension']][$row['label']] ?? 0) + 1;
        }

        $result = $this->emptyResult();
        foreach ($rows as $row) {
            $dimension = $row['dimension'];
            $label = $row['label'];
            // Equal names of different entries get their code, as in Insights ("Chest pain (901)").
            if (null !== $row['code'] && ($labelCounts[$dimension][$label] ?? 0) > 1) {
                $label .= ' ('.$row['code'].')';
            }

            $result[$dimension][] = [
                'label' => $label,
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
