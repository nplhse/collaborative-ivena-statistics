<?php

declare(strict_types=1);

namespace App\Statistics\ClosureAnalytics\Infrastructure\Query;

use App\Statistics\ClosureAnalytics\Application\DTO\ClosureAnalyticsCriteria;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeBurdenTotals;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeClock;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeHourDraft;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeMetricKind;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeProvisionalReason;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeRelevance;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeSeriesScope;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeStratum;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

final readonly class ClosureVolumeProjectionQuery
{
    public function __construct(private Connection $connection)
    {
    }

    /**
     * @param list<int> $hospitalIds
     */
    public function hasRows(array $hospitalIds): bool
    {
        if ([] === $hospitalIds) {
            return false;
        }

        // Only existence matters: EXISTS stops at the first row, COUNT(*) read them all (#1195).
        return (bool) $this->connection->fetchOne(
            'SELECT EXISTS (SELECT 1 FROM closure_volume_population WHERE hospital_id IN (:hospital_ids))',
            ['hospital_ids' => $hospitalIds],
            ['hospital_ids' => ArrayParameterType::INTEGER],
        );
    }

    /**
     * Sums the closure hours of the scope for the overview burden (#2740). A population hour (hospital, speciality,
     * department, metric, wall-clock bucket) counts once: among its rows that overlap the period, the one with the
     * earliest reference cutoff. Each hour is weighted with the share of its bucket inside the period, measured on
     * the wall clock: a bucket inside the period counts in full, also the repeated hour of the fall-back night, whose
     * one bucket holds both passes (#2772). A period bound inside that repeated hour is read as its first pass.
     */
    public function burdenTotals(
        ClosureAnalyticsCriteria $criteria,
        ClosureVolumeStratum $stratum,
        \DateTimeImmutable $periodTo,
    ): ClosureVolumeBurdenTotals {
        if ([] === ($criteria->scope->hospitalIds ?? [])) {
            return ClosureVolumeBurdenTotals::fromSums(null, null, false, false, 0);
        }
        [$base, $params, $types] = ClosureTemporalSql::base($criteria);
        $from = $criteria->period->from;
        $params['volume_metrics'] = $stratum->metricValues();
        $params['volume_scope'] = ClosureVolumeSeriesScope::Department->sqlValue();
        $params['volume_hospital_ids'] = $criteria->scope->hospitalIds;
        $params['burden_from'] = $from instanceof \DateTimeImmutable ? ClosureVolumeClock::wall($from)->format('Y-m-d H:i:s') : null;
        $params['burden_to'] = ClosureVolumeClock::wall($periodTo)->format('Y-m-d H:i:s');
        $types['volume_metrics'] = ArrayParameterType::STRING;
        $types['volume_scope'] = ParameterType::STRING;
        $types['volume_hospital_ids'] = ArrayParameterType::INTEGER;
        $types['burden_from'] = ParameterType::STRING;
        $types['burden_to'] = ParameterType::STRING;

        // The matched events belong to these hospitals anyway; naming them lets the planner read only their rows
        // through the population index instead of the whole table (#2110).
        $sql = <<<SQL
WITH {$base},
clipped AS (
    SELECT h.hospital_id, h.speciality_id, h.department_id, h.metric_kind, h.bucket_start, h.reference_cutoff, h.event_id,
           h.observed_area, h.expected_area,
           EXTRACT(EPOCH FROM (
               LEAST(h.bucket_end, CAST(:burden_to AS timestamp))
               - GREATEST(h.bucket_start, COALESCE(CAST(:burden_from AS timestamp), h.bucket_start))
           )) AS overlap_seconds,
           EXTRACT(EPOCH FROM (h.bucket_end - h.bucket_start)) AS wall_seconds
    FROM closure_volume_hour h
    JOIN (
        SELECT DISTINCT CAST(v.event_key AS integer) AS event_id
        FROM valid_closures v
    ) matched ON matched.event_id = h.event_id
    WHERE h.hospital_id IN (:volume_hospital_ids)
      AND h.scope = :volume_scope
      AND h.in_closure = TRUE
      AND h.metric_kind IN (:volume_metrics)
      AND h.closure_relevance <> 'none'
),
population_hours AS (
    SELECT DISTINCT ON (hospital_id, speciality_id, department_id, metric_kind, bucket_start)
           observed_area,
           expected_area,
           CASE WHEN wall_seconds > 0 THEN overlap_seconds / wall_seconds ELSE 0 END AS fraction
    FROM clipped
    WHERE overlap_seconds > 0
    ORDER BY hospital_id, speciality_id, department_id, metric_kind, bucket_start, reference_cutoff, event_id
)
SELECT SUM(observed_area * fraction) AS observed,
       SUM(expected_area * fraction) AS expected,
       COALESCE(BOOL_OR(expected_area IS NULL), FALSE) AS partial_reference,
       COALESCE(BOOL_OR(observed_area IS NULL), FALSE) AS partial_observation,
       COUNT(*) AS hour_count
FROM population_hours
SQL;
        // Like ClosureTemporalQuery (#2589): JIT compilation costs more than it saves for this query.
        /** @var array{observed: string|null, expected: string|null, partial_reference: bool, partial_observation: bool, hour_count: int|string} $row */
        $row = $this->connection->transactional(function () use ($sql, $params, $types): array|false {
            $this->connection->executeStatement('SET LOCAL jit = off');

            return $this->connection->fetchAssociative($sql, $params, $types);
        });

        return ClosureVolumeBurdenTotals::fromSums(
            $this->nullableFloat($row['observed']),
            $this->nullableFloat($row['expected']),
            $row['partial_reference'],
            $row['partial_observation'],
            (int) $row['hour_count'],
        );
    }

    /**
     * @param list<int> $hospitalIds
     *
     * @return list<ClosureVolumeHourDraft>
     */
    public function draftsForEvent(
        int $eventId,
        array $hospitalIds,
        ClosureVolumeStratum $stratum,
        ClosureVolumeSeriesScope $scope = ClosureVolumeSeriesScope::Department,
    ): array {
        if ($eventId <= 0 || [] === $hospitalIds) {
            return [];
        }
        $params = [
            'event_id' => $eventId,
            'hospital_ids' => $hospitalIds,
            'volume_metrics' => $stratum->metricValues(),
            'volume_scope' => $scope->sqlValue(),
        ];
        $types = [
            'event_id' => ParameterType::INTEGER,
            'hospital_ids' => ArrayParameterType::INTEGER,
            'volume_metrics' => ArrayParameterType::STRING,
            'volume_scope' => ParameterType::STRING,
        ];

        /** @var list<array<string, int|string|null>> $rows */
        $rows = $this->connection->fetchAllAssociative(<<<SQL
SELECT {$this->columns()}
FROM closure_volume_hour
WHERE event_id = :event_id
  AND scope = :volume_scope
  AND hospital_id IN (:hospital_ids)
  AND metric_kind IN (:volume_metrics)
  AND closure_relevance <> 'none'
ORDER BY bucket_start ASC, metric_kind ASC, speciality_id ASC, department_id ASC
SQL, $params, $types);

        return array_map($this->draft(...), $rows);
    }

    /**
     * @param list<int> $hospitalIds
     *
     * @return list<ClosureVolumeHourDraft>
     */
    public function draftsForEventBarLayers(
        int $eventId,
        array $hospitalIds,
        ClosureVolumeSeriesScope $scope = ClosureVolumeSeriesScope::Department,
    ): array {
        if ($eventId <= 0 || [] === $hospitalIds) {
            return [];
        }

        /** @var list<array<string, int|string|null>> $rows */
        $rows = $this->connection->fetchAllAssociative(<<<SQL
SELECT {$this->columns()}
FROM closure_volume_hour
WHERE event_id = :event_id
  AND scope = :volume_scope
  AND hospital_id IN (:hospital_ids)
  AND closure_relevance <> 'none'
ORDER BY bucket_start ASC, metric_kind ASC, speciality_id ASC, department_id ASC
SQL, [
            'event_id' => $eventId,
            'hospital_ids' => $hospitalIds,
            'volume_scope' => $scope->sqlValue(),
        ], [
            'event_id' => ParameterType::INTEGER,
            'hospital_ids' => ArrayParameterType::INTEGER,
            'volume_scope' => ParameterType::STRING,
        ]);

        return array_map($this->draft(...), $rows);
    }

    /**
     * Whether the event closed each metric in at least one of its departments.
     *
     * @param list<int> $hospitalIds
     *
     * @return array<string, bool> metric => closed
     */
    public function metricRelevance(int $eventId, array $hospitalIds): array
    {
        if ($eventId <= 0 || [] === $hospitalIds) {
            return [];
        }
        /** @var array<string, bool|int|string> $rows */
        $rows = $this->connection->fetchAllKeyValue(
            <<<'SQL'
SELECT m.metric_kind, bool_or(m.closure_relevance IS NOT NULL) AS closed
FROM closure_volume_population p
CROSS JOIN LATERAL (VALUES
    ('emergency', p.emergency_closure_relevance),
    ('inpatient', p.inpatient_closure_relevance),
    ('outpatient', p.outpatient_closure_relevance),
    ('resus', p.resus_closure_relevance),
    ('cathlab', p.cathlab_closure_relevance)
) m(metric_kind, closure_relevance)
WHERE p.event_id = :event_id AND p.scope = 'department' AND p.hospital_id IN (:hospital_ids)
GROUP BY m.metric_kind
SQL,
            ['event_id' => $eventId, 'hospital_ids' => $hospitalIds],
            ['event_id' => ParameterType::INTEGER, 'hospital_ids' => ArrayParameterType::INTEGER],
        );

        return array_map($this->boolean(...), $rows);
    }

    /**
     * @param list<int> $hospitalIds
     *
     * @return iterable<array<string, int|string>>
     */
    public function hospitalHours(array $hospitalIds, \DateTimeImmutable $from, \DateTimeImmutable $to): iterable
    {
        if ([] === $hospitalIds) {
            return [];
        }

        /** @var iterable<array<string, int|string>> $rows */
        $rows = $this->connection->iterateAssociative(
            <<<'SQL'
SELECT hospital_id,
       urgency_code,
       to_char(date_trunc('hour', created_at), 'YYYY-MM-DD HH24:00:00') AS hour_start,
       COUNT(*)::int AS base_count,
       COUNT(*) FILTER (WHERE requires_resus IS TRUE)::int AS resus_count,
       COUNT(*) FILTER (WHERE requires_cathlab IS TRUE)::int AS cathlab_count
FROM allocation_stats_projection
WHERE hospital_id IN (:hospital_ids)
  AND created_at >= :from
  AND created_at < :to
GROUP BY hospital_id, urgency_code, date_trunc('hour', created_at)
SQL,
            [
                'hospital_ids' => $hospitalIds,
                'from' => ClosureVolumeClock::wall($from)->format('Y-m-d H:i:s'),
                'to' => ClosureVolumeClock::wall($to)->format('Y-m-d H:i:s'),
            ],
            [
                'hospital_ids' => ArrayParameterType::INTEGER,
                'from' => ParameterType::STRING,
                'to' => ParameterType::STRING,
            ],
        );

        return $rows;
    }

    /**
     * Whole Berlin days from the first closure start to the last closure end of a hospital: the stand-in for closure
     * data coverage while its closure imports have no derived export period yet (#1013).
     *
     * @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable}|null
     */
    public function closureEventSpan(int $hospitalId): ?array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT MIN(starts_at) AS first_start, MAX(ends_at) AS last_end FROM closure_event WHERE hospital_id = :hospital_id',
            ['hospital_id' => $hospitalId],
            ['hospital_id' => ParameterType::INTEGER],
        );
        if (false === $row || !\is_string($row['first_start'] ?? null) || !\is_string($row['last_end'] ?? null)) {
            return null;
        }
        $zone = ClosureVolumeClock::zone();

        return [
            new \DateTimeImmutable($row['first_start'], $zone)->setTime(0, 0),
            new \DateTimeImmutable($row['last_end'], $zone)->setTime(0, 0)->modify('+1 day'),
        ];
    }

    /**
     * @param list<int> $hospitalIds
     *
     * @return list<array{id: int, departmentId: int, departmentName: string, specialityId: int, careLevel: string, startsAt: \DateTimeImmutable, endsAt: \DateTimeImmutable}>
     */
    public function eventMembers(int $eventId, array $hospitalIds): array
    {
        if ($eventId <= 0 || [] === $hospitalIds) {
            return [];
        }
        /** @var list<array<string, int|string>> $rows */
        $rows = $this->connection->fetchAllAssociative(
            <<<'SQL'
SELECT ai.id, ai.department_id, d.name AS department_name, ai.speciality_id, cl.care_level, ai.starts_at, ai.ends_at
FROM closure_analysis_interval ai
INNER JOIN closure_analysis_care_level cl ON cl.analysis_interval_id = ai.id
INNER JOIN department d ON d.id = ai.department_id
WHERE ai.event_id = :event_id
  AND ai.hospital_id IN (:hospital_ids)
ORDER BY d.name ASC, cl.care_level ASC
SQL,
            ['event_id' => $eventId, 'hospital_ids' => $hospitalIds],
            ['event_id' => ParameterType::INTEGER, 'hospital_ids' => ArrayParameterType::INTEGER],
        );
        $bounds = [];
        foreach ($rows as $row) {
            $bounds[] = [
                'id' => (int) $row['id'],
                'departmentId' => (int) $row['department_id'],
                'departmentName' => (string) $row['department_name'],
                'specialityId' => (int) $row['speciality_id'],
                'careLevel' => (string) $row['care_level'],
                'startsAt' => new \DateTimeImmutable((string) $row['starts_at']),
                'endsAt' => new \DateTimeImmutable((string) $row['ends_at']),
            ];
        }

        return $bounds;
    }

    /**
     * @param list<int> $departmentIds
     * @param list<int> $hospitalIds
     *
     * @return list<array{start: string, end: string, label: string}>
     */
    public function otherClosures(
        int $hospitalId,
        array $hospitalIds,
        array $departmentIds,
        int $eventId,
        \DateTimeImmutable $from,
        \DateTimeImmutable $to,
    ): array {
        if (!\in_array($hospitalId, $hospitalIds, true) || [] === $departmentIds) {
            return [];
        }
        /** @var list<array<string, int|string|null>> $rows */
        $rows = $this->connection->fetchAllAssociative(
            <<<'SQL'
SELECT d.name AS department_name, ai.starts_at, ai.ends_at
FROM closure_analysis_interval ai
JOIN department d ON d.id = ai.department_id
WHERE ai.hospital_id = :hospital
  AND ai.department_id IN (:department_ids)
  AND ai.ends_at > :from
  AND ai.starts_at < :to
  AND ai.event_id <> :event_id
ORDER BY ai.starts_at ASC, ai.id ASC
SQL,
            [
                'hospital' => $hospitalId,
                'department_ids' => $departmentIds,
                'from' => ClosureVolumeClock::wall($from)->format('Y-m-d H:i:s'),
                'to' => ClosureVolumeClock::wall($to)->format('Y-m-d H:i:s'),
                'event_id' => $eventId,
            ],
            [
                'hospital' => ParameterType::INTEGER,
                'department_ids' => ArrayParameterType::INTEGER,
                'from' => ParameterType::STRING,
                'to' => ParameterType::STRING,
                'event_id' => ParameterType::INTEGER,
            ],
        );

        $others = [];
        foreach ($rows as $row) {
            $start = new \DateTimeImmutable((string) $row['starts_at']);
            $end = new \DateTimeImmutable((string) $row['ends_at']);
            $others[] = [
                'start' => ClosureVolumeClock::wall($start)->format('Y-m-d H:i:s'),
                'end' => ClosureVolumeClock::wall($end)->format('Y-m-d H:i:s'),
                'label' => (string) $row['department_name'],
            ];
        }

        return $others;
    }

    private function columns(): string
    {
        return 'event_id, scope, speciality_id, hospital_id, department_id, metric_kind, '
            .'bucket_start, bucket_end, in_closure, observed_area, expected_area, '
            .'observed_hospital, expected_hospital, evaluable_seconds, bucket_seconds, '
            .'reference_slot_count, blocked_slot_count, reference_assignment_count, reference_mode, influenced, '
            .'quality, closure_relevance, closed_department_count, provisional, provisional_reason, reference_cutoff';
    }

    /**
     * @param array<string, int|string|null> $row
     */
    private function draft(array $row): ClosureVolumeHourDraft
    {
        $reason = $row['provisional_reason'];

        return new ClosureVolumeHourDraft(
            (int) $row['event_id'],
            (int) $row['hospital_id'],
            (string) $row['scope'],
            (int) $row['speciality_id'],
            (int) $row['department_id'],
            ClosureVolumeMetricKind::from((string) $row['metric_kind']),
            ClosureVolumeClock::wall(new \DateTimeImmutable((string) $row['bucket_start'])),
            ClosureVolumeClock::wall(new \DateTimeImmutable((string) $row['bucket_end'])),
            $this->boolean($row['in_closure']),
            $this->nullableFloat($row['observed_area']),
            $this->nullableFloat($row['expected_area']),
            $this->nullableFloat($row['observed_hospital']),
            $this->nullableFloat($row['expected_hospital']),
            (int) $row['evaluable_seconds'],
            (int) $row['bucket_seconds'],
            (int) $row['reference_slot_count'],
            (int) $row['blocked_slot_count'],
            (int) $row['reference_assignment_count'],
            (string) $row['reference_mode'],
            $this->boolean($row['influenced']),
            (string) $row['quality'],
            ClosureVolumeRelevance::from((string) $row['closure_relevance']),
            (int) $row['closed_department_count'],
            $this->boolean($row['provisional']),
            null === $reason || '' === $reason ? null : ClosureVolumeProvisionalReason::from((string) $reason),
            ClosureVolumeClock::wall(new \DateTimeImmutable((string) $row['reference_cutoff'])),
        );
    }

    private function boolean(int|string|bool|null $value): bool
    {
        return true === $value || 1 === $value || '1' === $value || 't' === $value || 'true' === $value;
    }

    private function nullableFloat(int|string|null $value): ?float
    {
        if (null === $value || '' === $value) {
            return null;
        }

        return (float) $value;
    }
}
