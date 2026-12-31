<?php

declare(strict_types=1);

namespace App\Statistics\ClosureAnalytics\Infrastructure\Query;

use App\Statistics\ClosureAnalytics\Application\DTO\ClosureAnalyticsCriteria;
use App\Statistics\ClosureAnalytics\Application\DTO\ClosureProfilePhaseStratumBreakdown;
use App\Statistics\ClosureAnalytics\Application\Profile\ClosureProfileKind;
use App\Statistics\ClosureAnalytics\Application\Profile\ClosureProfilePhaseTotals;
use App\Statistics\ClosureAnalytics\Application\Profile\ClosureProfileRef;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureCoverage;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeClock;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeReferenceConfig;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeStratum;
use Doctrine\DBAL\Connection;

/** Totals of a closure profile before, during and after its closures. */
final readonly class ClosureProfilePhaseQuery
{
    use WithoutJitTrait;

    public function __construct(
        private Connection $connection,
        private ClosureVolumeReferenceConfig $referenceConfig,
        private ClosureCoverageQuery $coverage,
    ) {
    }

    /**
     * @return list<ClosureProfilePhaseStratumBreakdown>
     */
    public function assignmentPhaseBreakdown(ClosureAnalyticsCriteria $criteria): array
    {
        $profile = $criteria->profile;
        if (!$profile instanceof ClosureProfileRef) {
            return [];
        }

        [$base, $params, $types] = ClosureTemporalSql::base($criteria);
        $hours = $this->contextHours();
        $populationSql = $this->assignmentPopulationSql($profile);
        $candidatePopulationSql = $this->assignmentCandidatePopulationSql($profile);
        ClosureProfileSql::bindProfileAssignmentParams($profile, $params, $types);

        $perEventSelects = [];
        foreach (ClosureVolumeStratum::choices() as $stratum) {
            $filter = $this->allocationStratumSql('a', $stratum);
            $prefix = $stratum->value;
            $perEventSelects[] = sprintf(
                'COUNT(DISTINCT a.id) FILTER (WHERE %s AND %s) AS %s_before',
                $this->eventPhaseSql('before', $hours),
                $filter,
                $prefix,
            );
            $perEventSelects[] = sprintf(
                'COUNT(DISTINCT a.id) FILTER (WHERE %s AND %s) AS %s_during',
                $this->eventPhaseSql('during', $hours),
                $filter,
                $prefix,
            );
            $perEventSelects[] = sprintf(
                'COUNT(DISTINCT a.id) FILTER (WHERE %s AND %s) AS %s_after',
                $this->eventPhaseSql('after', $hours),
                $filter,
                $prefix,
            );
        }

        /** @var list<array<string, int|string|float|null>> $rows */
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
window_bounds AS (
    SELECT MIN(starts_at) - ({$hours} * INTERVAL '1 hour') AS min_created,
           MAX(ends_at) + ({$hours} * INTERVAL '1 hour') AS max_created
    FROM profile_events
),
candidates AS (
    SELECT a.id,
           a.hospital_id,
           a.speciality_id,
           a.department_id,
           a.urgency,
           a.requires_resus,
           a.requires_cathlab,
           a.created_at
    FROM allocation a
    INNER JOIN window_bounds wb ON TRUE
    WHERE a.hospital_id IN (SELECT DISTINCT hospital_id FROM profile_events)
      AND a.created_at >= wb.min_created
      AND a.created_at < wb.max_created
      AND {$this->inProjectionSql()}
      {$candidatePopulationSql}
)
SELECT pe.event_id,
       pe.hospital_id,
       pe.starts_at,
       pe.ends_at,
       COUNT(a.id)::int AS allocation_count,
       {$this->sqlJoin($perEventSelects)}
FROM profile_events pe
LEFT JOIN candidates a ON a.hospital_id = pe.hospital_id
   AND a.created_at >= pe.starts_at - ({$hours} * INTERVAL '1 hour')
   AND a.created_at < pe.ends_at + ({$hours} * INTERVAL '1 hour')
   {$populationSql}
GROUP BY pe.event_id, pe.hospital_id, pe.starts_at, pe.ends_at
SQL, $params, $types);

        // #1842: an event is evaluable when allocation imports cover its whole window; a covered event without
        // allocations is a real 0/0/0. Without derived export periods a zero cannot be told from a missing import,
        // so the event then needs at least one allocation in its window, as before.
        $coverageByHospital = [];
        $evaluableRows = [];
        foreach ($rows as $row) {
            $hospitalId = (int) $row['hospital_id'];
            if (!\array_key_exists($hospitalId, $coverageByHospital)) {
                $coverageByHospital[$hospitalId] = $this->coverage->allocations($hospitalId);
            }
            $coverage = $coverageByHospital[$hospitalId];
            $evaluable = $coverage instanceof ClosureCoverage
                ? $coverage->covers(
                    ClosureVolumeClock::hoursBefore($this->wallTime((string) $row['starts_at']), $hours),
                    ClosureVolumeClock::hoursAfter($this->wallTime((string) $row['ends_at']), $hours),
                )
                : (int) $row['allocation_count'] > 0;
            if ($evaluable) {
                $evaluableRows[] = $row;
            }
        }

        $evaluable = \count($evaluableRows);
        $breakdown = [];
        foreach (ClosureVolumeStratum::choices() as $stratum) {
            $prefix = $stratum->value;
            $totals = [];
            foreach (['before', 'during', 'after'] as $phase) {
                $totals[$phase] = array_sum(array_map(static fn (array $row): int => (int) $row[$prefix.'_'.$phase], $evaluableRows));
            }
            $breakdown[] = new ClosureProfilePhaseStratumBreakdown(
                $stratum,
                0 === $evaluable ? null : $totals['before'],
                0 === $evaluable ? null : $totals['before'] / $evaluable,
                0 === $evaluable ? null : $totals['during'],
                0 === $evaluable ? null : $totals['during'] / $evaluable,
                0 === $evaluable ? null : $totals['after'],
                0 === $evaluable ? null : $totals['after'] / $evaluable,
                $evaluable,
            );
        }

        return $breakdown;
    }

    /**
     * Observed and expected volume are only both set in hours of the quality `reliable` or `limited`. The queries do
     * not name the quality as well: the view calculates it, so PostgreSQL would expect far too few rows (#3507).
     */
    public function phase(ClosureAnalyticsCriteria $criteria, ClosureProfileRef $profile, ClosureVolumeStratum $stratum): ClosureProfilePhaseTotals
    {
        [$base, $params, $types] = ClosureTemporalSql::base($criteria);
        $stratumSql = ClosureProfileSql::stratumSql($stratum, $params, $types);
        $specialitySql = ClosureProfileSql::volumePredicate($profile, true);
        $rates = $this->fetchAssociativeWithoutJit(<<<SQL
WITH {$base},
usable AS (
    SELECT h.event_id, h.speciality_id, h.department_id, h.metric_kind,
           h.bucket_start, h.observed_area, h.expected_area, h.evaluable_seconds, h.reference_cutoff
    FROM closure_volume_hour h
    WHERE h.event_id IN (SELECT DISTINCT event_key::bigint FROM valid_closures)
      AND {$stratumSql}
      {$specialitySql}
      AND h.in_closure IS TRUE
      AND h.evaluable_seconds > 0
      AND h.observed_area IS NOT NULL
      AND h.expected_area IS NOT NULL
),
per_bucket AS (
    SELECT event_id, bucket_start,
           SUM(observed_area) AS observed_area,
           SUM(expected_area) AS expected_area,
           MAX(evaluable_seconds) AS evaluable_seconds
    FROM usable
    GROUP BY event_id, bucket_start
),
per_event AS (
    SELECT event_id,
           SUM(observed_area) / NULLIF(SUM(evaluable_seconds) / 3600.0, 0) AS observed_rate,
           SUM(expected_area) / NULLIF(SUM(evaluable_seconds) / 3600.0, 0) AS expected_rate
    FROM per_bucket
    GROUP BY event_id
)
SELECT COUNT(*)::int AS contributing,
       AVG(observed_rate) AS observed_mean,
       AVG(expected_rate) AS expected_mean
FROM per_event
SQL, $params, $types);
        $volume = $this->fetchAssociativeWithoutJit(<<<SQL
WITH {$base},
usable AS (
    SELECT h.hospital_id, h.speciality_id, h.department_id, h.metric_kind, h.bucket_start,
           h.observed_area, h.expected_area, h.reference_cutoff, h.event_id
    FROM closure_volume_hour h
    WHERE h.event_id IN (SELECT DISTINCT event_key::bigint FROM valid_closures)
      AND {$stratumSql}
      {$specialitySql}
      AND h.in_closure IS TRUE
      AND h.evaluable_seconds > 0
      AND h.observed_area IS NOT NULL
      AND h.expected_area IS NOT NULL
)
SELECT SUM(observed_area) AS observed_area, SUM(expected_area) AS expected_area
FROM (
    SELECT (array_agg(observed_area ORDER BY reference_cutoff ASC, event_id ASC))[1] AS observed_area,
           (array_agg(expected_area ORDER BY reference_cutoff ASC, event_id ASC))[1] AS expected_area
    FROM usable
    GROUP BY hospital_id, speciality_id, department_id, metric_kind, bucket_start
) deduped
SQL, $params, $types);
        $reused = false !== $this->fetchOneWithoutJit(<<<SQL
WITH {$base},
usable AS (
    SELECT h.event_id, h.hospital_id, h.speciality_id, h.department_id, h.metric_kind, h.bucket_start
    FROM closure_volume_hour h
    WHERE h.event_id IN (SELECT DISTINCT event_key::bigint FROM valid_closures)
      AND {$stratumSql}
      {$specialitySql}
      AND h.in_closure IS TRUE
      AND h.evaluable_seconds > 0
      AND h.observed_area IS NOT NULL
      AND h.expected_area IS NOT NULL
)
SELECT 1
FROM usable
GROUP BY hospital_id, speciality_id, department_id, metric_kind, bucket_start
HAVING COUNT(DISTINCT event_id) > 1
LIMIT 1
SQL, $params, $types);
        $contributing = false === $rates ? 0 : (int) $rates['contributing'];

        return new ClosureProfilePhaseTotals(
            $contributing,
            false === $rates ? null : $this->nullableFloat($rates['observed_mean']),
            false === $rates ? null : $this->nullableFloat($rates['expected_mean']),
            false === $volume ? null : $this->nullableFloat($volume['observed_area']),
            false === $volume ? null : $this->nullableFloat($volume['expected_area']),
            false !== $reused,
            $contributing < $this->referenceConfig->minimumReferenceSlots,
        );
    }

    private function wallTime(string $value): \DateTimeImmutable
    {
        return new \DateTimeImmutable($value, new \DateTimeZone('Europe/Berlin'));
    }

    private function nullableFloat(mixed $value): ?float
    {
        if (null === $value || '' === $value) {
            return null;
        }

        return (float) $value;
    }

    private function contextHours(): int
    {
        return ClosureVolumeReferenceConfig::CONTEXT_HOURS;
    }

    private function assignmentPopulationSql(ClosureProfileRef $profile): string
    {
        return match ($profile->kind) {
            ClosureProfileKind::Department => 'AND a.department_id = :profile_department_id',
            ClosureProfileKind::Speciality => 'AND a.speciality_id = :profile_speciality_id',
            default => <<<'SQL'
AND a.speciality_id IN (
    SELECT DISTINCT ai.speciality_id
    FROM closure_analysis_interval ai
    WHERE ai.event_id = pe.event_id
      AND ai.hospital_id = pe.hospital_id
)
SQL,
        };
    }

    private function assignmentCandidatePopulationSql(ClosureProfileRef $profile): string
    {
        return match ($profile->kind) {
            ClosureProfileKind::Department => 'AND a.department_id = :profile_department_id',
            ClosureProfileKind::Speciality => 'AND a.speciality_id = :profile_speciality_id',
            default => '',
        };
    }

    private function allocationStratumSql(string $alias, ClosureVolumeStratum $stratum): string
    {
        $urgency = $stratum->urgencyCode();
        if (null !== $urgency) {
            return sprintf('%s.urgency = %d', $alias, $urgency);
        }

        return match ($stratum) {
            ClosureVolumeStratum::Resus => sprintf('%s.requires_resus IS TRUE', $alias),
            ClosureVolumeStratum::Cathlab => sprintf('%s.requires_cathlab IS TRUE', $alias),
            default => 'TRUE',
        };
    }

    /**
     * `allocation.created_at` and the event bounds are both Berlin wall-clock timestamps without a zone, so they are
     * compared as they are, like on the event page. Converting only one side shifted the phases by the UTC offset (#1020).
     */
    private function eventPhaseSql(string $phase, int $hours): string
    {
        return match ($phase) {
            'before' => "a.created_at >= pe.starts_at - ({$hours} * INTERVAL '1 hour') AND a.created_at < pe.starts_at",
            'during' => 'a.created_at >= pe.starts_at AND a.created_at < pe.ends_at',
            'after' => "a.created_at >= pe.ends_at AND a.created_at < pe.ends_at + ({$hours} * INTERVAL '1 hour')",
            default => 'FALSE',
        };
    }

    /**
     * @param list<string> $parts
     */
    private function sqlJoin(array $parts): string
    {
        return implode(",\n           ", $parts);
    }

    /**
     * Same allocations as the other statistics surfaces (#1790).
     */
    private function inProjectionSql(): string
    {
        return ClosureAllocationPopulationSql::inProjection('a');
    }
}
