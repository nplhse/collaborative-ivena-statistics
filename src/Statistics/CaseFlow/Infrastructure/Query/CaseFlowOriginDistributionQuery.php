<?php

declare(strict_types=1);

namespace App\Statistics\CaseFlow\Infrastructure\Query;

use App\Statistics\Application\DTO\StatisticsDrawerFilter;
use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\Statistics\Application\Insights\InsightPopulationFilter;
use App\Statistics\CaseFlow\Infrastructure\Query\Dto\CaseFlowOriginRow;
use App\Statistics\Infrastructure\Query\Privacy\HospitalIdList;
use App\Statistics\Infrastructure\Query\ProjectionResultCache;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

final readonly class CaseFlowOriginDistributionQuery
{
    public function __construct(
        private Connection $connection,
        private ProjectionResultCache $cache,
    ) {
    }

    /**
     * Cached until the projection, a hospital or a dispatch area changes (#2346); the period is keyed by its first and
     * last projection row. The dispatch-area scope reads `hospital`, the origin names `dispatch_area`.
     *
     * @return list<CaseFlowOriginRow>
     */
    public function fetch(
        ?\DateTimeImmutable $from,
        ?\DateTimeImmutable $toExclusive,
        StatisticsScopeCriteria $scope,
        ?int $originStateId = null,
        ?StatisticsDrawerFilter $drawerFilter = null,
        CaseFlowDispatchAreaMatch $dispatchAreaMatch = CaseFlowDispatchAreaMatch::Related,
        ?InsightPopulationFilter $population = null,
    ): array {
        if (CaseFlowSqlFilter::isImpossibleScope($scope, $originStateId)) {
            return [];
        }

        if ($population instanceof InsightPopulationFilter && $population->isEmpty()) {
            return [];
        }

        return $this->cache->get(
            'case_flow_origin_distribution',
            $this->compute(...),
            [new StatisticsPeriodBounds($from, $toExclusive), $scope, $originStateId, $drawerFilter, $dispatchAreaMatch, $population],
            ['hospital', 'dispatch_area'],
        );
    }

    /**
     * @return list<CaseFlowOriginRow>
     */
    private function compute(
        StatisticsPeriodBounds $period,
        StatisticsScopeCriteria $scope,
        ?int $originStateId,
        ?StatisticsDrawerFilter $drawerFilter,
        CaseFlowDispatchAreaMatch $dispatchAreaMatch,
        ?InsightPopulationFilter $population,
    ): array {
        [$where, $params, $types] = CaseFlowSqlFilter::buildScopePeriodWhere(
            $period->from,
            $period->toExclusive,
            $scope,
            'asp',
            $originStateId,
            $drawerFilter,
            $dispatchAreaMatch,
        );

        if ($population instanceof InsightPopulationFilter) {
            $where .= ' AND '.$population->sqlInPredicate('subject_ids', 'asp');
            $params['subject_ids'] = $population->ids;
            $types['subject_ids'] = ArrayParameterType::INTEGER;
        }

        // Grouped by hospital first, so the hospitals behind each origin (#3292) cost no DISTINCT sort.
        $sql = <<<SQL
SELECT
    g.dispatch_area_id,
    da.name AS origin_name,
    SUM(g.case_count)::int AS case_count,
    SUM(g.emergency_count)::int AS emergency_count,
    STRING_AGG(g.hospital_id::text, ',') AS hospitals,
    STRING_AGG(g.hospital_id::text, ',') FILTER (WHERE g.emergency_count > 0) AS emergency_hospitals
FROM (
    SELECT
        asp.dispatch_area_id,
        asp.hospital_id,
        COUNT(*) AS case_count,
        COUNT(*) FILTER (WHERE asp.urgency_code = 1) AS emergency_count
    FROM allocation_stats_projection asp
    WHERE {$where}
    GROUP BY asp.dispatch_area_id, asp.hospital_id
) g
INNER JOIN dispatch_area da ON da.id = g.dispatch_area_id
GROUP BY g.dispatch_area_id, da.name
ORDER BY case_count DESC, da.name, g.dispatch_area_id
SQL;

        $rows = $this->connection->fetchAllAssociative($sql, $params, $types);

        return array_map(
            static fn (array $row): CaseFlowOriginRow => new CaseFlowOriginRow(
                (int) $row['dispatch_area_id'],
                (string) $row['origin_name'],
                (int) $row['case_count'],
                (int) $row['emergency_count'],
                HospitalIdList::parse($row['hospitals']),
                HospitalIdList::parse($row['emergency_hospitals']),
            ),
            $rows,
        );
    }
}
