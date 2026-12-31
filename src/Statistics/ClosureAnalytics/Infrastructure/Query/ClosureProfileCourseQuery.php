<?php

declare(strict_types=1);

namespace App\Statistics\ClosureAnalytics\Infrastructure\Query;

use App\Statistics\ClosureAnalytics\Application\DTO\ClosureAnalyticsCriteria;
use App\Statistics\ClosureAnalytics\Application\Profile\ClosureProfileCoursePoint;
use App\Statistics\ClosureAnalytics\Application\Profile\ClosureProfileCourseSeries;
use App\Statistics\ClosureAnalytics\Application\Profile\ClosureProfileKind;
use App\Statistics\ClosureAnalytics\Application\Profile\ClosureProfileRef;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeReferenceConfig;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeStratum;
use Doctrine\DBAL\Connection;

/** Hourly course of a closure profile around the start or the end of its closures. */
final readonly class ClosureProfileCourseQuery
{
    use WithoutJitTrait;

    public function __construct(
        private Connection $connection,
        private ClosureVolumeReferenceConfig $referenceConfig,
    ) {
    }

    /**
     * The allocations per hour of several course series with one query. Series 0 combines all specialities. The
     * values are rounded per event and series, so it can differ from the sum of the specialities.
     *
     * @param list<int> $seriesIds
     *
     * @return array<int, array<string, list<int|null>>> metric => values per hour, by series id
     */
    public function courseBarSeries(ClosureAnalyticsCriteria $criteria, bool $alignToEnd, array $seriesIds): array
    {
        $profile = $criteria->profile;
        if (!$profile instanceof ClosureProfileRef || [] === $seriesIds) {
            return [];
        }

        [$base, $params, $types] = ClosureTemporalSql::base($criteria);
        $anchor = $alignToEnd ? 'pe.ends_at' : 'pe.starts_at';
        [$firstOffset, $offsetEnd] = $this->courseOffsets($alignToEnd);
        $populationSql = $this->volumeHourPopulationSql($profile);
        ClosureProfileSql::bindProfileAssignmentParams($profile, $params, $types);

        $rows = $this->fetchAllAssociativeWithoutJit(<<<SQL
WITH {$base},
profile_events AS (
    SELECT DISTINCT CAST(v.event_key AS bigint) AS event_id,
           v.hospital_id,
           e.starts_at,
           e.ends_at
    FROM valid_closures v
    INNER JOIN closure_event e ON e.id = CAST(v.event_key AS bigint)
),
offsets AS (
    {$this->courseOffsetsSql($alignToEnd)}
),
bins AS (
    SELECT pe.event_id,
           o.hour_offset,
           {$anchor} + (o.hour_offset * INTERVAL '1 hour') AS bin_start,
           {$anchor} + ((o.hour_offset + 1) * INTERVAL '1 hour') AS bin_end
    FROM profile_events pe
    CROSS JOIN offsets o
),
per_event_bucket AS (
    SELECT CASE WHEN GROUPING(h.speciality_id) = 1 THEN 0 ELSE h.speciality_id END AS series_id,
           b.hour_offset,
           b.event_id,
           COALESCE(SUM(
               CASE WHEN h.metric_kind = 'emergency'
                   THEN h.observed_area * EXTRACT(EPOCH FROM (LEAST(h.bucket_end, b.bin_end) - GREATEST(h.bucket_start, b.bin_start))) / NULLIF(h.bucket_seconds, 0)
               END
           ), 0)::int AS sk1,
           COALESCE(SUM(
               CASE WHEN h.metric_kind = 'inpatient'
                   THEN h.observed_area * EXTRACT(EPOCH FROM (LEAST(h.bucket_end, b.bin_end) - GREATEST(h.bucket_start, b.bin_start))) / NULLIF(h.bucket_seconds, 0)
               END
           ), 0)::int AS sk2,
           COALESCE(SUM(
               CASE WHEN h.metric_kind = 'outpatient'
                   THEN h.observed_area * EXTRACT(EPOCH FROM (LEAST(h.bucket_end, b.bin_end) - GREATEST(h.bucket_start, b.bin_start))) / NULLIF(h.bucket_seconds, 0)
               END
           ), 0)::int AS sk3,
           COALESCE(SUM(
               CASE WHEN h.metric_kind = 'resus'
                   THEN h.observed_area * EXTRACT(EPOCH FROM (LEAST(h.bucket_end, b.bin_end) - GREATEST(h.bucket_start, b.bin_start))) / NULLIF(h.bucket_seconds, 0)
               END
           ), 0)::int AS resus,
           COALESCE(SUM(
               CASE WHEN h.metric_kind = 'cathlab'
                   THEN h.observed_area * EXTRACT(EPOCH FROM (LEAST(h.bucket_end, b.bin_end) - GREATEST(h.bucket_start, b.bin_start))) / NULLIF(h.bucket_seconds, 0)
               END
           ), 0)::int AS cathlab
    FROM bins b
    INNER JOIN closure_volume_hour h
        ON h.event_id = b.event_id
       AND h.scope = 'speciality'
       AND h.closure_relevance <> 'none'
       AND h.bucket_start < b.bin_end
       AND h.bucket_end > b.bin_start
       AND h.observed_area IS NOT NULL
       AND h.bucket_seconds > 0
       {$populationSql}
    GROUP BY GROUPING SETS ((b.hour_offset, b.event_id, h.speciality_id), (b.hour_offset, b.event_id))
)
SELECT series_id,
       hour_offset,
       SUM(sk1)::int AS sk1,
       SUM(sk2)::int AS sk2,
       SUM(sk3)::int AS sk3,
       SUM(resus)::int AS resus,
       SUM(cathlab)::int AS cathlab
FROM per_event_bucket
GROUP BY series_id, hour_offset
SQL, $params, $types);

        $bySeries = [];
        foreach ($rows as $row) {
            $bySeries[(int) $row['series_id']][(int) $row['hour_offset']] = $row;
        }

        $series = [];
        foreach ($seriesIds as $seriesId) {
            foreach (['sk1', 'sk2', 'sk3', 'resus', 'cathlab'] as $key) {
                $values = [];
                for ($offset = $firstOffset; $offset < $offsetEnd; ++$offset) {
                    $row = $bySeries[$seriesId][$offset] ?? null;
                    $values[] = \is_array($row) ? (int) ($row[$key] ?? 0) : null;
                }
                $series[$seriesId][$key] = $values;
            }
        }

        return $series;
    }

    /**
     * Observed and expected volume are only both set in hours of the quality `reliable` or `limited`. The query does
     * not name the quality as well: the view calculates it, so PostgreSQL would expect far too few rows (#3507).
     *
     * @return list<ClosureProfileCourseSeries>
     */
    public function course(ClosureAnalyticsCriteria $criteria, ClosureVolumeStratum $stratum, bool $alignToEnd): array
    {
        $profile = $criteria->profile;
        if (!$profile instanceof ClosureProfileRef) {
            return [];
        }
        [$base, $params, $types] = ClosureTemporalSql::base($criteria);
        $anchor = $alignToEnd ? 'pe.ends_at' : 'pe.starts_at';
        $stratumSql = ClosureProfileSql::stratumSql($stratum, $params, $types);
        $specialitySql = ClosureProfileSql::volumePredicate($profile, false);
        $includeCombined = ClosureProfileKind::Speciality !== $profile->kind;
        $combinedCte = $includeCombined ? <<<'SQL'
,
per_combined AS (
    SELECT event_id,
           0 AS series_id,
           hour_offset,
           SUM(observed_part) / NULLIF(SUM(evaluable_overlap) / 3600.0, 0) AS observed_rate,
           SUM(expected_part) / NULLIF(SUM(evaluable_overlap) / 3600.0, 0) AS expected_rate,
           SUM(reliable_overlap) AS reliable_overlap,
           SUM(usable_overlap) AS usable_overlap
    FROM (
        SELECT event_id, hour_offset, bucket_start,
               SUM(observed_part) AS observed_part,
               SUM(expected_part) AS expected_part,
               MAX(evaluable_overlap) AS evaluable_overlap,
               SUM(reliable_overlap) AS reliable_overlap,
               MAX(usable_overlap) AS usable_overlap
        FROM piece
        GROUP BY event_id, hour_offset, bucket_start
    ) once_per_bucket
    GROUP BY event_id, hour_offset
)
SQL : '';
        $rates = $includeCombined
            ? 'SELECT * FROM per_series UNION ALL SELECT * FROM per_combined'
            : 'SELECT * FROM per_series';

        $rows = $this->fetchAllAssociativeWithoutJit(<<<SQL
WITH {$base},
profile_events AS (
    SELECT DISTINCT e.id AS event_id, e.starts_at, e.ends_at
    FROM closure_event e
    WHERE e.id IN (SELECT DISTINCT event_key::bigint FROM valid_closures)
),
offsets AS (
    {$this->courseOffsetsSql($alignToEnd)}
),
bins AS (
    SELECT pe.event_id,
           o.hour_offset,
           {$anchor} + (o.hour_offset * INTERVAL '1 hour') AS bin_start,
           {$anchor} + ((o.hour_offset + 1) * INTERVAL '1 hour') AS bin_end
    FROM profile_events pe
    CROSS JOIN offsets o
),
usable AS (
    SELECT h.event_id, h.speciality_id, h.bucket_start, h.observed_area, h.expected_area,
           h.evaluable_seconds, h.bucket_seconds, h.quality, b.hour_offset,
           EXTRACT(EPOCH FROM (LEAST(h.bucket_end, b.bin_end) - GREATEST(h.bucket_start, b.bin_start))) AS overlap_seconds
    FROM closure_volume_hour h
    INNER JOIN bins b
        ON b.event_id = h.event_id
       AND h.bucket_start < b.bin_end
       AND h.bucket_end > b.bin_start
    WHERE {$stratumSql}
      AND {$specialitySql}
      AND h.evaluable_seconds > 0
      AND h.bucket_seconds > 0
      AND h.observed_area IS NOT NULL
      AND h.expected_area IS NOT NULL
),
piece AS (
    SELECT event_id, speciality_id, hour_offset, bucket_start,
           SUM(observed_area * overlap_seconds / bucket_seconds) AS observed_part,
           SUM(expected_area * overlap_seconds / bucket_seconds) AS expected_part,
           MAX(evaluable_seconds * overlap_seconds / bucket_seconds) AS evaluable_overlap,
           SUM(overlap_seconds) FILTER (WHERE quality = 'reliable') AS reliable_overlap,
           SUM(overlap_seconds) AS usable_overlap
    FROM usable
    WHERE overlap_seconds > 0
    GROUP BY event_id, speciality_id, hour_offset, bucket_start
),
per_series AS (
    SELECT event_id, speciality_id AS series_id, hour_offset,
           SUM(observed_part) / NULLIF(SUM(evaluable_overlap) / 3600.0, 0) AS observed_rate,
           SUM(expected_part) / NULLIF(SUM(evaluable_overlap) / 3600.0, 0) AS expected_rate,
           SUM(reliable_overlap) AS reliable_overlap,
           SUM(usable_overlap) AS usable_overlap
    FROM piece
    GROUP BY event_id, speciality_id, hour_offset
){$combinedCte},
rates AS (
    {$rates}
)
SELECT r.series_id,
       r.hour_offset,
       COUNT(*)::int AS event_count,
       percentile_cont(0.25) WITHIN GROUP (ORDER BY r.observed_rate) AS observed_q1,
       percentile_cont(0.75) WITHIN GROUP (ORDER BY r.observed_rate) AS observed_q3,
       AVG(r.observed_rate) AS observed_mean,
       AVG(r.expected_rate) AS expected_mean,
       SUM(r.reliable_overlap) / NULLIF(SUM(r.usable_overlap), 0) AS reliable_share,
       COALESCE(s.name, '') AS series_name
FROM rates r
LEFT JOIN speciality s ON s.id = r.series_id
GROUP BY r.series_id, r.hour_offset, s.name
ORDER BY s.name ASC, r.series_id ASC, r.hour_offset ASC
SQL, $params, $types);

        $hospitalSql = $profile->hospitalId > 0 ? 'ai.hospital_id = :profile_hospital_id' : 'TRUE';
        $influenced = $this->courseFlags($base, $params, $types, $anchor, $stratumSql, $specialitySql, $hospitalSql, true);
        $boundaries = $this->courseFlags($base, $params, $types, $anchor, $stratumSql, $specialitySql, $hospitalSql, false);
        $closureShares = $this->courseClosureShares($base, $params, $types, $anchor);
        $grouped = [];
        foreach ($rows as $row) {
            $seriesId = (int) $row['series_id'];
            $grouped[$seriesId]['name'] = (string) $row['series_name'];
            $grouped[$seriesId]['points'][(int) $row['hour_offset']] = $row;
        }
        $specialitySeries = 0;
        foreach (array_keys($grouped) as $seriesId) {
            if (0 !== $seriesId) {
                ++$specialitySeries;
            }
        }
        if ($includeCombined && $specialitySeries < 2) {
            unset($grouped[0]);
        }

        $series = [];
        [$firstOffset, $offsetEnd] = $this->courseOffsets($alignToEnd);
        foreach ($grouped as $seriesId => $data) {
            $points = [];
            for ($offset = $firstOffset; $offset < $offsetEnd; ++$offset) {
                $row = $data['points'][$offset] ?? null;
                $eventCount = \is_array($row) ? (int) $row['event_count'] : 0;
                $points[] = new ClosureProfileCoursePoint(
                    $offset,
                    $eventCount,
                    \is_array($row) ? $this->nullableFloat($row['observed_q1']) : null,
                    \is_array($row) ? $this->nullableFloat($row['observed_q3']) : null,
                    \is_array($row) ? $this->nullableFloat($row['observed_mean']) : null,
                    \is_array($row) ? $this->nullableFloat($row['expected_mean']) : null,
                    \is_array($row) ? (float) ($row['reliable_share'] ?? 0) : 0.0,
                    $influenced[$offset] ?? false,
                    $boundaries[$offset] ?? false,
                    $eventCount < $this->referenceConfig->minimumReferenceSlots,
                    $closureShares[$offset] ?? 0.0,
                );
            }
            $series[] = new ClosureProfileCourseSeries($seriesId, $data['name'], 0 === $seriesId, $points);
        }

        return $series;
    }

    /**
     * @param array<string, mixed> $params
     * @param array<string, mixed> $types
     *
     * @return array<int, bool>
     */
    private function courseFlags(
        string $base,
        array $params,
        array $types,
        string $anchor,
        string $stratumSql,
        string $specialitySql,
        string $hospitalSql,
        bool $influenced,
    ): array {
        $intervalSpeciality = str_replace(
            ['h.speciality_id', 'h.department_id'],
            ['ai.speciality_id', 'ai.department_id'],
            $specialitySql,
        );
        $select = $influenced
            ? <<<SQL
SELECT b.hour_offset, BOOL_OR(h.influenced OR h.quality = 'influenced') AS marked
FROM bins b
INNER JOIN closure_volume_hour h
    ON h.event_id = b.event_id
   AND h.bucket_start < b.bin_end
   AND h.bucket_end > b.bin_start
WHERE {$stratumSql}
  AND {$specialitySql}
GROUP BY b.hour_offset
SQL
            : <<<SQL
SELECT b.hour_offset, TRUE AS marked
FROM bins b
INNER JOIN closure_analysis_interval ai ON ai.event_id = b.event_id
WHERE {$hospitalSql}
  AND {$intervalSpeciality}
  AND (
      (ai.starts_at >= b.bin_start AND ai.starts_at < b.bin_end)
      OR (ai.ends_at >= b.bin_start AND ai.ends_at < b.bin_end)
  )
GROUP BY b.hour_offset
SQL;

        $rows = $this->fetchAllAssociativeWithoutJit(<<<SQL
WITH {$base},
profile_events AS (
    SELECT DISTINCT e.id AS event_id, e.starts_at, e.ends_at
    FROM closure_event e
    WHERE e.id IN (SELECT DISTINCT event_key::bigint FROM valid_closures)
),
offsets AS (
    {$this->courseOffsetsSql('pe.ends_at' === $anchor)}
),
bins AS (
    SELECT pe.event_id,
           o.hour_offset,
           {$anchor} + (o.hour_offset * INTERVAL '1 hour') AS bin_start,
           {$anchor} + ((o.hour_offset + 1) * INTERVAL '1 hour') AS bin_end
    FROM profile_events pe
    CROSS JOIN offsets o
)
{$select}
SQL, $params, $types);
        $flags = [];
        foreach ($rows as $row) {
            $flags[(int) $row['hour_offset']] = $this->asBool($row['marked']);
        }

        return $flags;
    }

    /**
     * @param array<string, mixed> $params
     * @param array<string, mixed> $types
     *
     * @return array<int, float>
     */
    private function courseClosureShares(
        string $base,
        array $params,
        array $types,
        string $anchor,
    ): array {
        $rows = $this->fetchAllAssociativeWithoutJit(<<<SQL
WITH {$base},
profile_events AS (
    SELECT DISTINCT e.id AS event_id, e.starts_at, e.ends_at
    FROM closure_event e
    WHERE e.id IN (SELECT DISTINCT event_key::bigint FROM valid_closures)
),
offsets AS (
    {$this->courseOffsetsSql('pe.ends_at' === $anchor)}
),
bins AS (
    SELECT pe.event_id,
           o.hour_offset,
           {$anchor} + (o.hour_offset * INTERVAL '1 hour') AS bin_start,
           {$anchor} + ((o.hour_offset + 1) * INTERVAL '1 hour') AS bin_end,
           pe.starts_at,
           pe.ends_at
    FROM profile_events pe
    CROSS JOIN offsets o
)
SELECT b.hour_offset,
       AVG(CASE WHEN b.starts_at < b.bin_end AND b.ends_at > b.bin_start THEN 1.0 ELSE 0.0 END) AS closure_share
FROM bins b
GROUP BY b.hour_offset
SQL, $params, $types);
        $shares = [];
        foreach ($rows as $row) {
            $shares[(int) $row['hour_offset']] = (float) $row['closure_share'];
        }

        return $shares;
    }

    private function asBool(mixed $value): bool
    {
        return true === $value || 1 === $value || '1' === $value || 't' === $value || 'true' === $value;
    }

    private function nullableFloat(mixed $value): ?float
    {
        if (null === $value || '' === $value) {
            return null;
        }

        return (float) $value;
    }

    /**
     * Course hours around the anchor: the full context outside the closure, a few hours inside it.
     *
     * @return array{0: int, 1: int} first offset and the offset after the last one
     */
    private function courseOffsets(bool $alignToEnd): array
    {
        $outside = ClosureVolumeReferenceConfig::CONTEXT_HOURS;
        $inside = ClosureVolumeReferenceConfig::INNER_FOCUS_HOURS;

        return $alignToEnd ? [-$inside, $outside] : [-$outside, $inside];
    }

    private function courseOffsetsSql(bool $alignToEnd): string
    {
        [$first, $end] = $this->courseOffsets($alignToEnd);

        return sprintf('SELECT gs AS hour_offset FROM generate_series(%d, %d) AS gs', $first, $end - 1);
    }

    private function volumeHourPopulationSql(ClosureProfileRef $profile): string
    {
        return match ($profile->kind) {
            ClosureProfileKind::Department => 'AND h.department_id = :profile_department_id',
            ClosureProfileKind::Speciality => 'AND h.speciality_id = :profile_speciality_id',
            default => '',
        };
    }
}
