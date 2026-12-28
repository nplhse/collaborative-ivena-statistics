<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Infrastructure\Query;

use Cois\Plugin\EdVisit\Application\Contract\VisitDistributionReaderInterface;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;

/**
 * Visits per value and hospital for the widgets of the statistics overview (#2844), see VisitDistributionReaderInterface.
 */
final readonly class VisitDistributionQuery implements VisitDistributionReaderInterface
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    #[\Override]
    public function byMtsCategory(array $hospitalIds, ?\DateTimeImmutable $from, ?\DateTimeImmutable $toExclusive): array
    {
        return $this->countBy('v.mts_category', '', $hospitalIds, $from, $toExclusive);
    }

    #[\Override]
    public function byArrivalMode(array $hospitalIds, ?\DateTimeImmutable $from, ?\DateTimeImmutable $toExclusive): array
    {
        return $this->countBy('v.arrival_mode', '', $hospitalIds, $from, $toExclusive);
    }

    #[\Override]
    public function byMtsIndicator(array $hospitalIds, ?\DateTimeImmutable $from, ?\DateTimeImmutable $toExclusive): array
    {
        return $this->countBy(
            'COALESCE(a.target_code, v.mts_indicator)',
            "LEFT JOIN encounter_mts_alias a ON a.kind = 'indicator' AND a.code = v.mts_indicator",
            $hospitalIds,
            $from,
            $toExclusive,
        );
    }

    /**
     * @param literal-string $value
     * @param literal-string $join
     * @param list<int>      $hospitalIds
     *
     * @return array<int, array<string, int>>
     */
    private function countBy(string $value, string $join, array $hospitalIds, ?\DateTimeImmutable $from, ?\DateTimeImmutable $toExclusive): array
    {
        $rows = $this->connection->fetchAllAssociative(<<<SQL
            SELECT e.hospital_id, COALESCE({$value}, :notDocumented) AS value, COUNT(*) AS visits
            FROM encounter e
            JOIN ed_visit v ON v.encounter_id = e.id
            {$join}
            WHERE e.hospital_id IN (:hospitals)
              AND (CAST(:from AS timestamp) IS NULL OR e.anchor_at >= :from)
              AND (CAST(:to AS timestamp) IS NULL OR e.anchor_at < :to)
            GROUP BY 1, 2
            ORDER BY 1, 2
            SQL,
            ['notDocumented' => self::NOT_DOCUMENTED, 'hospitals' => $hospitalIds, 'from' => $from, 'to' => $toExclusive],
            ['hospitals' => ArrayParameterType::INTEGER, 'from' => Types::DATETIME_IMMUTABLE, 'to' => Types::DATETIME_IMMUTABLE],
        );

        $visits = [];
        foreach ($rows as $row) {
            $visits[(int) $row['hospital_id']][(string) $row['value']] = (int) $row['visits'];
        }

        return $visits;
    }
}
