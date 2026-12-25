<?php

declare(strict_types=1);

namespace App\Statistics\DataQuality\Infrastructure\Query;

use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\Statistics\Infrastructure\Query\ProjectionResultCache;
use Doctrine\DBAL\Connection;

final readonly class DataQualityHospitalAllocationCountsQuery
{
    public function __construct(
        private Connection $connection,
        private ProjectionResultCache $cache,
    ) {
    }

    /**
     * Cached until the projection changes (#3205).
     *
     * @return array<int, int> hospitalId => allocation count
     */
    public function fetch(
        ?int $indicationId,
        StatisticsPeriodBounds $period,
        StatisticsScopeCriteria $scope,
    ): array {
        if (\is_array($scope->hospitalIds) && [] === $scope->hospitalIds) {
            return [];
        }

        return $this->cache->get(
            'data_quality_hospital_cases',
            [$indicationId, $this->cache->periodKey($period->from, $period->toExclusive), $scope],
            fn (): array => $this->compute($indicationId, $period, $scope),
        );
    }

    /**
     * @return array<int, int>
     */
    private function compute(?int $indicationId, StatisticsPeriodBounds $period, StatisticsScopeCriteria $scope): array
    {
        [$where, $params, $types] = DataQualitySqlFilter::buildWhere(
            $indicationId,
            $period->from,
            $period->toExclusive,
            $scope,
        );

        $sql = <<<SQL
SELECT hospital_id, COUNT(*)::int AS allocation_count
FROM allocation_stats_projection
WHERE {$where}
GROUP BY hospital_id
ORDER BY hospital_id ASC
SQL;

        /** @var list<array{hospital_id: int|string, allocation_count: int|string}> $rows */
        $rows = $this->connection->executeQuery($sql, $params, $types)->fetchAllAssociative();

        $counts = [];
        foreach ($rows as $row) {
            $counts[(int) $row['hospital_id']] = (int) $row['allocation_count'];
        }

        return $counts;
    }
}
