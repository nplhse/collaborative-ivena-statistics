<?php

declare(strict_types=1);

namespace App\Statistics\CaseFlow\Infrastructure\Query;

use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\Statistics\Application\Mapping\StatisticsTransportTimeSql;
use App\Statistics\Infrastructure\Query\ProjectionResultCache;
use Doctrine\DBAL\Connection;

final readonly class CaseFlowBaselineQuery
{
    public function __construct(
        private Connection $connection,
        private ProjectionResultCache $cache,
    ) {
    }

    /**
     * Cached until the projection changes (#581); the period is keyed by its first and last projection row.
     *
     * @return array{meanTransport: ?float, fullTierPercent: ?float}
     */
    public function fetchPublicBaseline(
        ?\DateTimeImmutable $from,
        ?\DateTimeImmutable $toExclusive,
    ): array {
        return $this->cache->get(
            'case_flow_public_baseline',
            $this->computePublicBaseline(...),
            [new StatisticsPeriodBounds($from, $toExclusive)],
        );
    }

    /**
     * @return array{meanTransport: ?float, fullTierPercent: ?float}
     */
    private function computePublicBaseline(
        StatisticsPeriodBounds $period,
    ): array {
        $publicScope = StatisticsScopeCriteria::public();
        [$where, $params, $types] = CaseFlowSqlFilter::buildScopePeriodWhere($period->from, $period->toExclusive, $publicScope);
        $meanTransport = StatisticsTransportTimeSql::meanPreciseMinutes('asp');

        $sql = <<<SQL
SELECT
    {$meanTransport} AS mean_transport_minutes,
    COUNT(*) FILTER (WHERE asp.hospital_tier_code = 3)::FLOAT / NULLIF(COUNT(*), 0) * 100 AS full_tier_percent
FROM allocation_stats_projection asp
WHERE {$where}
SQL;

        $row = $this->connection->fetchAssociative($sql, $params, $types);
        if (false === $row) {
            return ['meanTransport' => null, 'fullTierPercent' => null];
        }

        return [
            'meanTransport' => null !== $row['mean_transport_minutes'] ? (float) $row['mean_transport_minutes'] : null,
            'fullTierPercent' => null !== $row['full_tier_percent'] ? (float) $row['full_tier_percent'] : null,
        ];
    }
}
