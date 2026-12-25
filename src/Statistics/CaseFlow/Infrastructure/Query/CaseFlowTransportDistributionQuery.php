<?php

declare(strict_types=1);

namespace App\Statistics\CaseFlow\Infrastructure\Query;

use App\Statistics\Application\DTO\StatisticsDrawerFilter;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\Statistics\Application\Mapping\StatisticsTransportTimeBucketSql;
use App\Statistics\CaseFlow\Infrastructure\Query\Dto\CaseFlowBucketRow;
use App\Statistics\Infrastructure\Query\ProjectionResultCache;
use Doctrine\DBAL\Connection;

final readonly class CaseFlowTransportDistributionQuery
{
    public function __construct(
        private Connection $connection,
        private ProjectionResultCache $cache,
    ) {
    }

    /**
     * @return list<CaseFlowBucketRow>
     */
    public function fetchTransportTime(
        ?\DateTimeImmutable $from,
        ?\DateTimeImmutable $toExclusive,
        StatisticsScopeCriteria $scope,
        ?int $originStateId = null,
        ?StatisticsDrawerFilter $drawerFilter = null,
    ): array {
        return $this->fetchBucketed($from, $toExclusive, $scope, StatisticsTransportTimeBucketSql::CASE_EXPRESSION, $originStateId, $drawerFilter);
    }

    /**
     * Cached until the projection or a hospital changes (#2346); the dispatch-area scope reads `hospital`.
     *
     * @return list<CaseFlowBucketRow>
     */
    private function fetchBucketed(
        ?\DateTimeImmutable $from,
        ?\DateTimeImmutable $toExclusive,
        StatisticsScopeCriteria $scope,
        string $bucketExpression,
        ?int $originStateId = null,
        ?StatisticsDrawerFilter $drawerFilter = null,
    ): array {
        if (CaseFlowSqlFilter::isImpossibleScope($scope, $originStateId)) {
            return [];
        }

        return $this->cache->get(
            'case_flow_transport_distribution',
            [$this->cache->periodKey($from, $toExclusive), $scope, $bucketExpression, $originStateId, $drawerFilter],
            fn (): array => $this->computeBucketed($from, $toExclusive, $scope, $bucketExpression, $originStateId, $drawerFilter),
            ['hospital'],
        );
    }

    /**
     * @return list<CaseFlowBucketRow>
     */
    private function computeBucketed(
        ?\DateTimeImmutable $from,
        ?\DateTimeImmutable $toExclusive,
        StatisticsScopeCriteria $scope,
        string $bucketExpression,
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

        $sql = <<<SQL
SELECT
    bucket_key,
    COUNT(*) AS case_count
FROM (
    SELECT {$bucketExpression} AS bucket_key
    FROM allocation_stats_projection asp
    WHERE {$where}
) sub
GROUP BY bucket_key
ORDER BY case_count DESC, bucket_key
SQL;

        $rows = $this->connection->fetchAllAssociative($sql, $params, $types);

        return array_map(
            static fn (array $row): CaseFlowBucketRow => new CaseFlowBucketRow(
                (string) $row['bucket_key'],
                (int) $row['case_count'],
            ),
            $rows,
        );
    }
}
