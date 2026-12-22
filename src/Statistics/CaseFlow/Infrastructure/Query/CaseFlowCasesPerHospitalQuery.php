<?php

declare(strict_types=1);

namespace App\Statistics\CaseFlow\Infrastructure\Query;

use App\Statistics\Application\DTO\StatisticsDrawerFilter;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\Statistics\Application\Mapping\StatisticsTransportTimeSql;
use App\Statistics\Infrastructure\Query\ProjectionResultCache;
use Doctrine\DBAL\Connection;

/**
 * Cases per contributing hospital of one Case Flow population (#2516), the input of the comparison rule. Unlike
 * {@see \App\Statistics\Infrastructure\Query\Privacy\CasesPerHospitalQuery} it uses the Case Flow conditions
 * ({@see CaseFlowSqlFilter}), so a dispatch-area scope counts the hospitals of the chosen match.
 */
final readonly class CaseFlowCasesPerHospitalQuery
{
    public function __construct(
        private Connection $connection,
        private ProjectionResultCache $cache,
    ) {
    }

    /**
     * Cached until the projection or a hospital changes; the catchment match reads `hospital`.
     *
     * @param bool $validTransportOnly count only cases with a valid transport time, the values of the mean (#2869)
     *
     * @return array<int, int> hospital id => number of cases, only hospitals with cases
     */
    public function fetch(
        ?\DateTimeImmutable $from,
        ?\DateTimeImmutable $toExclusive,
        StatisticsScopeCriteria $scope,
        ?int $originStateId,
        ?StatisticsDrawerFilter $drawerFilter,
        CaseFlowDispatchAreaMatch $dispatchAreaMatch,
        bool $validTransportOnly = false,
    ): array {
        if (CaseFlowSqlFilter::isImpossibleScope($scope, $originStateId)) {
            return [];
        }

        return $this->cache->get(
            'case_flow_cases_per_hospital',
            [$this->cache->periodKey($from, $toExclusive), $scope, $originStateId, $drawerFilter, $dispatchAreaMatch, $validTransportOnly],
            fn (): array => $this->compute($from, $toExclusive, $scope, $originStateId, $drawerFilter, $dispatchAreaMatch, $validTransportOnly),
            ['hospital'],
        );
    }

    /**
     * @return array<int, int>
     */
    private function compute(
        ?\DateTimeImmutable $from,
        ?\DateTimeImmutable $toExclusive,
        StatisticsScopeCriteria $scope,
        ?int $originStateId,
        ?StatisticsDrawerFilter $drawerFilter,
        CaseFlowDispatchAreaMatch $dispatchAreaMatch,
        bool $validTransportOnly,
    ): array {
        [$where, $params, $types] = CaseFlowSqlFilter::buildScopePeriodWhere(
            $from,
            $toExclusive,
            $scope,
            'asp',
            $originStateId,
            $drawerFilter,
            $dispatchAreaMatch,
        );

        if ($validTransportOnly) {
            $where .= ' AND '.StatisticsTransportTimeSql::validCondition('asp');
        }

        $rows = $this->connection->fetchAllKeyValue(
            sprintf('SELECT asp.hospital_id, COUNT(*) FROM allocation_stats_projection asp WHERE %s GROUP BY asp.hospital_id', $where),
            $params,
            $types,
        );

        $cases = [];
        foreach ($rows as $hospitalId => $count) {
            $cases[(int) $hospitalId] = (int) $count;
        }

        return $cases;
    }
}
