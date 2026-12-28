<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Infrastructure\Query;

use Cois\Plugin\EdVisit\Application\Contract\VisitDurationReaderInterface;
use Cois\Plugin\EdVisit\Application\Overview\ProcessInterval;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;

/**
 * Durations for the widgets of the statistics overview (#2844), see VisitDurationReaderInterface.
 */
final readonly class VisitDurationQuery implements VisitDurationReaderInterface
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    #[\Override]
    public function admissionToPhysician(array $hospitalIds, ?\DateTimeImmutable $from, ?\DateTimeImmutable $toExclusive): array
    {
        $rows = $this->fetch(<<<'SQL'
            SELECT hospital_id, COUNT(*) AS visits, SUM(minutes) AS minutes
            FROM durations
            WHERE minutes BETWEEN 0 AND :maxMinutes
            GROUP BY hospital_id
            ORDER BY hospital_id
            SQL, 'v.ed_admission_at', 'v.first_physician_at', $hospitalIds, $from, $toExclusive);

        $durations = [];
        foreach ($rows as $row) {
            $durations[(int) $row['hospital_id']] = ['visits' => (int) $row['visits'], 'minutes' => (int) $row['minutes']];
        }

        return $durations;
    }

    #[\Override]
    public function physicianToDischargeByMtsCategory(array $hospitalIds, ?\DateTimeImmutable $from, ?\DateTimeImmutable $toExclusive): array
    {
        // The row without a hospital holds the percentiles over all hospitals of the category.
        $rows = $this->fetch(<<<'SQL'
            SELECT category, hospital_id, COUNT(*) AS visits,
                   percentile_cont(0.1) WITHIN GROUP (ORDER BY minutes) AS p10,
                   percentile_cont(0.25) WITHIN GROUP (ORDER BY minutes) AS q1,
                   percentile_cont(0.5) WITHIN GROUP (ORDER BY minutes) AS median,
                   percentile_cont(0.75) WITHIN GROUP (ORDER BY minutes) AS q3,
                   percentile_cont(0.9) WITHIN GROUP (ORDER BY minutes) AS p90
            FROM durations
            WHERE minutes BETWEEN 0 AND :maxMinutes
            GROUP BY GROUPING SETS ((category), (category, hospital_id))
            ORDER BY category, hospital_id
            SQL, 'v.first_physician_at', 'v.ed_discharge_at', $hospitalIds, $from, $toExclusive);

        $visits = [];
        foreach ($rows as $row) {
            if (null !== $row['hospital_id']) {
                $visits[(string) $row['category']][(int) $row['hospital_id']] = (int) $row['visits'];
            }
        }

        $durations = [];
        foreach ($rows as $row) {
            if (null === $row['hospital_id']) {
                $durations[(string) $row['category']] = [
                    'p10' => (float) $row['p10'],
                    'q1' => (float) $row['q1'],
                    'median' => (float) $row['median'],
                    'q3' => (float) $row['q3'],
                    'p90' => (float) $row['p90'],
                    'visits' => $visits[(string) $row['category']] ?? [],
                ];
            }
        }

        return $durations;
    }

    /**
     * @param literal-string $select      reads `durations` (hospital_id, category, minutes)
     * @param literal-string $start
     * @param literal-string $end
     * @param list<int>      $hospitalIds
     *
     * @return list<array<string, mixed>>
     */
    private function fetch(string $select, string $start, string $end, array $hospitalIds, ?\DateTimeImmutable $from, ?\DateTimeImmutable $toExclusive): array
    {
        return $this->connection->fetchAllAssociative(<<<SQL
            WITH durations AS (
                SELECT e.hospital_id, COALESCE(v.mts_category, :notDocumented) AS category,
                       FLOOR(EXTRACT(EPOCH FROM {$end} - {$start}) / 60)::int AS minutes
                FROM encounter e
                JOIN ed_visit v ON v.encounter_id = e.id
                WHERE e.hospital_id IN (:hospitals)
                  AND (CAST(:from AS timestamp) IS NULL OR e.anchor_at >= :from)
                  AND (CAST(:to AS timestamp) IS NULL OR e.anchor_at < :to)
            )
            {$select}
            SQL,
            [
                'notDocumented' => self::NOT_DOCUMENTED,
                'hospitals' => $hospitalIds,
                'from' => $from,
                'to' => $toExclusive,
                'maxMinutes' => ProcessInterval::MAX_PLAUSIBLE_MINUTES,
            ],
            ['hospitals' => ArrayParameterType::INTEGER, 'from' => Types::DATETIME_IMMUTABLE, 'to' => Types::DATETIME_IMMUTABLE],
        );
    }
}
