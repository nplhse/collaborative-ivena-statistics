<?php

declare(strict_types=1);

namespace App\Statistics\DataQuality\Infrastructure\Query;

use App\Import\Domain\Enum\ImportStatus;
use App\Import\Domain\Enum\ImportType;
use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * Last day with data of each hospital that has allocations in the period and scope (#578). The indication filter is
 * left out on purpose: a rare indication would otherwise make every hospital look out of date.
 *
 * The last day is the later of the end of the hospital's covered export periods (completed or partial allocation
 * imports; an export ending exactly at midnight does not cover that day) and its last allocation in the projection.
 */
final readonly class DataQualityHospitalLastDataDayQuery
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * @return array<int, \DateTimeImmutable> hospital id => last day with data (midnight)
     */
    public function fetch(StatisticsPeriodBounds $period, StatisticsScopeCriteria $scope): array
    {
        if (\is_array($scope->hospitalIds) && [] === $scope->hospitalIds) {
            return [];
        }

        [$where, $params, $types] = DataQualitySqlFilter::buildWhere(null, $period->from, null, $scope, 'p');
        $having = '';
        if ($period->toExclusive instanceof \DateTimeImmutable) {
            $having = 'HAVING MIN(p.created_at) < :period_end';
            $params['period_end'] = $period->toExclusive->format('Y-m-d H:i:s');
        }

        $params['import_type'] = ImportType::ALLOCATION->value;
        $params['import_statuses'] = [ImportStatus::COMPLETED->value, ImportStatus::PARTIAL->value];
        $types['import_statuses'] = ArrayParameterType::STRING;

        $sql = <<<SQL
WITH scoped AS (
    SELECT p.hospital_id, MAX(p.created_at)::date AS last_case_day
    FROM allocation_stats_projection p
    WHERE {$where}
    GROUP BY p.hospital_id
    {$having}
), exported AS (
    SELECT i.hospital_id,
           MAX(CASE WHEN i.export_ends_at::time = TIME '00:00' THEN i.export_ends_at::date - 1 ELSE i.export_ends_at::date END) AS last_export_day
    FROM import i
    WHERE i.hospital_id IN (SELECT hospital_id FROM scoped)
      AND i.type = :import_type
      AND i.status IN (:import_statuses)
      AND i.export_ends_at IS NOT NULL
    GROUP BY i.hospital_id
)
SELECT s.hospital_id, GREATEST(s.last_case_day, e.last_export_day) AS last_day
FROM scoped s
LEFT JOIN exported e ON e.hospital_id = s.hospital_id
ORDER BY s.hospital_id
SQL;

        /** @var list<array{hospital_id: int|string, last_day: string}> $rows */
        $rows = $this->connection->executeQuery($sql, $params, $types)->fetchAllAssociative();

        $lastDays = [];
        foreach ($rows as $row) {
            $lastDays[(int) $row['hospital_id']] = new \DateTimeImmutable($row['last_day'].' 00:00:00');
        }

        return $lastDays;
    }
}
