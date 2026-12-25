<?php

declare(strict_types=1);

namespace App\Statistics\CaseFlow\Infrastructure\Query;

use App\Statistics\Application\DTO\StatisticsDrawerFilter;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\Statistics\CaseFlow\Infrastructure\Query\Dto\CaseFlowDestinationPoolRow;
use App\Statistics\Infrastructure\Query\ProjectionResultCache;
use Doctrine\DBAL\Connection;

final readonly class CaseFlowDestinationStructureQuery
{
    public function __construct(
        private Connection $connection,
        private ProjectionResultCache $cache,
    ) {
    }

    /**
     * @return list<CaseFlowDestinationPoolRow>
     */
    public function fetchByTier(
        ?\DateTimeImmutable $from,
        ?\DateTimeImmutable $toExclusive,
        StatisticsScopeCriteria $scope,
        ?int $originStateId = null,
        ?StatisticsDrawerFilter $drawerFilter = null,
    ): array {
        return $this->fetchGrouped($from, $toExclusive, $scope, 'asp.hospital_tier_code::TEXT', false, $originStateId, $drawerFilter);
    }

    /**
     * @return list<CaseFlowDestinationPoolRow>
     */
    public function fetchByLocation(
        ?\DateTimeImmutable $from,
        ?\DateTimeImmutable $toExclusive,
        StatisticsScopeCriteria $scope,
        ?int $originStateId = null,
        ?StatisticsDrawerFilter $drawerFilter = null,
    ): array {
        return $this->fetchGrouped($from, $toExclusive, $scope, 'asp.hospital_location_code::TEXT', false, $originStateId, $drawerFilter);
    }

    /**
     * @return list<CaseFlowDestinationPoolRow>
     */
    public function fetchBySize(
        ?\DateTimeImmutable $from,
        ?\DateTimeImmutable $toExclusive,
        StatisticsScopeCriteria $scope,
        ?int $originStateId = null,
        ?StatisticsDrawerFilter $drawerFilter = null,
    ): array {
        return $this->fetchGrouped($from, $toExclusive, $scope, 'h.size', true, $originStateId, $drawerFilter);
    }

    /**
     * Cached until the projection or a hospital changes (#2346); the period is keyed by its first and last projection
     * row. The size grouping and the dispatch-area scope read `hospital`, so its writes make new keys too.
     *
     * @return list<CaseFlowDestinationPoolRow>
     */
    private function fetchGrouped(
        ?\DateTimeImmutable $from,
        ?\DateTimeImmutable $toExclusive,
        StatisticsScopeCriteria $scope,
        string $column,
        bool $joinHospital,
        ?int $originStateId = null,
        ?StatisticsDrawerFilter $drawerFilter = null,
    ): array {
        if (CaseFlowSqlFilter::isImpossibleScope($scope, $originStateId)) {
            return [];
        }

        return $this->cache->get(
            'case_flow_destination_structure',
            [$this->cache->periodKey($from, $toExclusive), $scope, $column, $originStateId, $drawerFilter],
            fn (): array => $this->computeGrouped($from, $toExclusive, $scope, $column, $joinHospital, $originStateId, $drawerFilter),
            ['hospital'],
        );
    }

    /**
     * @return list<CaseFlowDestinationPoolRow>
     */
    private function computeGrouped(
        ?\DateTimeImmutable $from,
        ?\DateTimeImmutable $toExclusive,
        StatisticsScopeCriteria $scope,
        string $column,
        bool $joinHospital,
        ?int $originStateId,
        ?StatisticsDrawerFilter $drawerFilter,
    ): array {
        [$where, $params, $types] = CaseFlowSqlFilter::buildScopePeriodWhere(
            $from,
            $toExclusive,
            $scope,
            'asp',
            $originStateId,
            $drawerFilter,
        );
        $join = $joinHospital ? 'INNER JOIN hospital h ON h.id = asp.hospital_id' : '';

        $sql = <<<SQL
SELECT
    COALESCE({$column}, 'unknown') AS pool_key,
    COUNT(*) AS case_count,
    COUNT(DISTINCT asp.hospital_id) AS hospital_count
FROM allocation_stats_projection asp
{$join}
WHERE {$where}
GROUP BY COALESCE({$column}, 'unknown')
ORDER BY case_count DESC, pool_key
SQL;

        $rows = $this->connection->fetchAllAssociative($sql, $params, $types);

        return array_map(
            static fn (array $row): CaseFlowDestinationPoolRow => new CaseFlowDestinationPoolRow(
                (string) $row['pool_key'],
                (int) $row['case_count'],
                (int) $row['hospital_count'],
            ),
            $rows,
        );
    }
}
