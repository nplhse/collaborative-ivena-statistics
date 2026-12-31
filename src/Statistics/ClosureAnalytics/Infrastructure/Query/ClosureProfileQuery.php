<?php

declare(strict_types=1);

namespace App\Statistics\ClosureAnalytics\Infrastructure\Query;

use App\Statistics\ClosureAnalytics\Application\DTO\ClosureAnalyticsCriteria;
use App\Statistics\ClosureAnalytics\Application\Profile\ClosureProfileCareCount;
use App\Statistics\ClosureAnalytics\Application\Profile\ClosureProfileCourseSeries;
use App\Statistics\ClosureAnalytics\Application\Profile\ClosureProfileCoverage;
use App\Statistics\ClosureAnalytics\Application\Profile\ClosureProfileDepartment;
use App\Statistics\ClosureAnalytics\Application\Profile\ClosureProfileKind;
use App\Statistics\ClosureAnalytics\Application\Profile\ClosureProfileLabels;
use App\Statistics\ClosureAnalytics\Application\Profile\ClosureProfileMember;
use App\Statistics\ClosureAnalytics\Application\Profile\ClosureProfilePhaseTotals;
use App\Statistics\ClosureAnalytics\Application\Profile\ClosureProfileRef;
use App\Statistics\ClosureAnalytics\Application\Profile\ClosureProfileView;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeStratum;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Psr\Clock\ClockInterface;

/** One closure profile: header data, durations, departments and data coverage. */
final readonly class ClosureProfileQuery
{
    use WithoutJitTrait;

    private const int QUARTILE_MINIMUM = 5;
    private const int COVERAGE_YEAR_ORIGIN = 2015;
    private const int COVERAGE_YEAR_COLUMNS = 5;

    public function __construct(
        private Connection $connection,
        private ClockInterface $clock,
        private ClosureProfileLabels $labels,
        private ClosureProfileCourseQuery $courses,
        private ClosureProfilePhaseQuery $phases,
    ) {
    }

    public function view(ClosureAnalyticsCriteria $criteria, ClosureVolumeStratum $stratum): ?ClosureProfileView
    {
        $profile = $criteria->profile;
        if (!$profile instanceof ClosureProfileRef || !$this->exists($profile, $criteria->scope->hospitalIds ?? [])) {
            return null;
        }

        $hospital = ['name' => '', 'public_id' => ''];
        if ($profile->hospitalId > 0) {
            $loaded = $this->hospital($profile->hospitalId);
            if (null === $loaded) {
                return null;
            }
            $hospital = $loaded;
        }

        $eventIds = $this->eventIds($criteria);
        [$base, $params, $types] = ClosureTemporalSql::base($criteria);
        $duration = $this->duration($base, $params, $types, $profile, $eventIds);
        $members = ClosureProfileKind::Group === $profile->kind
            ? $this->groupMembers($profile)
            : $this->specialityMembers($base, $params, $types);
        $title = match ($profile->kind) {
            ClosureProfileKind::Speciality => $this->specialityName($profile->specialityId()),
            ClosureProfileKind::Group => $this->groupTitle($members),
            ClosureProfileKind::Hospital => $hospital['name'],
            ClosureProfileKind::Department => $this->departmentName((int) $profile->key),
            ClosureProfileKind::ClosureUnit => $profile->key,
        };
        $careLevels = $this->careLevels($base, $params, $types);
        $departments = $this->departments($profile, $base, $params, $types, $members);

        return $this->assemble(
            $profile,
            $eventIds,
            $title,
            $hospital,
            $duration,
            $careLevels,
            $members,
            $departments,
            $this->coverage($base, $params, $types),
            $this->courses->course($profile, $eventIds, $stratum, false),
            $this->courses->course($profile, $eventIds, $stratum, true),
            $this->phases->phase($profile, $eventIds, $stratum),
            $this->heatmap($eventIds),
        );
    }

    /**
     * The closures of the profile that match the criteria. A page resolves them once and passes the ids on (#3517).
     *
     * @return list<int>
     */
    public function eventIds(ClosureAnalyticsCriteria $criteria): array
    {
        [$base, $params, $types] = ClosureTemporalSql::base($criteria);
        $rows = $this->fetchAllAssociativeWithoutJit(<<<SQL
WITH {$base}
SELECT DISTINCT event_key::bigint AS event_id
FROM valid_closures
SQL, $params, $types);

        return array_map(static fn (array $row): int => (int) $row['event_id'], $rows);
    }

    /**
     * @param list<int>                              $eventIds
     * @param array{name: string, public_id: string} $hospital
     * @param array{
     *     eventCount: int,
     *     usableEventCount: int,
     *     medianMinutes: ?float,
     *     q1Minutes: ?float,
     *     q3Minutes: ?float,
     *     meanMinutes: ?float,
     *     individualMinutes: list<float>
     * } $duration
     * @param list<ClosureProfileCareCount>    $careLevels
     * @param list<ClosureProfileMember>       $members
     * @param list<ClosureProfileDepartment>   $departments
     * @param list<ClosureProfileCourseSeries> $startCourse
     * @param list<ClosureProfileCourseSeries> $endCourse
     * @param list<list<int>>                  $heatmap
     */
    private function assemble(
        ClosureProfileRef $profile,
        array $eventIds,
        string $title,
        array $hospital,
        array $duration,
        array $careLevels,
        array $members,
        array $departments,
        ClosureProfileCoverage $coverage,
        array $startCourse,
        array $endCourse,
        ClosureProfilePhaseTotals $phase,
        array $heatmap,
    ): ClosureProfileView {
        return new ClosureProfileView(
            $profile,
            $eventIds,
            $title,
            $hospital['name'],
            $hospital['public_id'],
            $duration['eventCount'],
            $duration['usableEventCount'],
            $duration['medianMinutes'],
            $duration['q1Minutes'],
            $duration['q3Minutes'],
            $duration['meanMinutes'],
            $duration['individualMinutes'],
            $duration['eventCount'] > 0 && $duration['eventCount'] < self::QUARTILE_MINIMUM,
            $careLevels,
            $members,
            $departments,
            $coverage,
            $startCourse,
            $endCourse,
            $phase,
            $heatmap,
        );
    }

    /**
     * @param list<int> $hospitalIds
     */
    private function exists(ClosureProfileRef $profile, array $hospitalIds): bool
    {
        if ([] === $hospitalIds || ($profile->hospitalId > 0 && !\in_array($profile->hospitalId, $hospitalIds, true))) {
            return false;
        }
        $scopeParams = ['hospital_ids' => $hospitalIds];
        $scopeTypes = ['hospital_ids' => ArrayParameterType::INTEGER];

        return match ($profile->kind) {
            ClosureProfileKind::Hospital => false !== $this->connection->fetchOne(
                'SELECT 1 FROM hospital WHERE id = :id AND id IN (:hospital_ids) LIMIT 1',
                ['id' => $profile->hospitalId] + $scopeParams,
                ['id' => Types::INTEGER] + $scopeTypes,
            ),
            ClosureProfileKind::Speciality => $profile->hospitalId > 0
                ? false !== $this->connection->fetchOne(<<<'SQL'
SELECT 1
FROM closure_analysis_interval
WHERE hospital_id = :hospital_id AND speciality_id = :speciality_id
UNION ALL
SELECT 1
FROM allocation
WHERE hospital_id = :hospital_id AND speciality_id = :speciality_id
  AND EXISTS (SELECT 1 FROM allocation_stats_projection pop WHERE pop.id = allocation.id)
LIMIT 1
SQL, [
                    'hospital_id' => $profile->hospitalId,
                    'speciality_id' => $profile->specialityId(),
                ], [
                    'hospital_id' => Types::INTEGER,
                    'speciality_id' => Types::INTEGER,
                ])
                : false !== $this->connection->fetchOne(<<<'SQL'
SELECT 1
FROM closure_analysis_interval
WHERE speciality_id = :speciality_id AND hospital_id IN (:hospital_ids)
UNION ALL
SELECT 1
FROM allocation
WHERE speciality_id = :speciality_id AND hospital_id IN (:hospital_ids)
  AND EXISTS (SELECT 1 FROM allocation_stats_projection pop WHERE pop.id = allocation.id)
LIMIT 1
SQL, ['speciality_id' => $profile->specialityId()] + $scopeParams, ['speciality_id' => Types::INTEGER] + $scopeTypes),
            ClosureProfileKind::Department => false !== $this->connection->fetchOne(<<<'SQL'
SELECT 1
FROM closure_analysis_interval
WHERE department_id = :department_id
  AND hospital_id IN (:hospital_ids)
  AND (:pinned = 0 OR hospital_id = :pinned)
LIMIT 1
SQL, [
                'department_id' => (int) $profile->key,
                'pinned' => $profile->hospitalId,
            ] + $scopeParams, [
                'department_id' => Types::INTEGER,
                'pinned' => Types::INTEGER,
            ] + $scopeTypes),
            ClosureProfileKind::ClosureUnit => false !== $this->connection->fetchOne(<<<'SQL'
SELECT 1
FROM closure_analysis_interval
WHERE hospital_id = :hospital_id
  AND hospital_id IN (:hospital_ids)
  AND closure_unit = :unit
LIMIT 1
SQL, [
                'hospital_id' => $profile->hospitalId,
                'unit' => $profile->key,
            ] + $scopeParams, [
                'hospital_id' => Types::INTEGER,
                'unit' => Types::STRING,
            ] + $scopeTypes),
            ClosureProfileKind::Group => false !== $this->connection->fetchOne(<<<SQL
WITH {$this->signature()}
SELECT 1 FROM profile_signature WHERE profile_key = :profile_key LIMIT 1
SQL, [
                'profile_hospital_id' => $profile->hospitalId,
                'profile_key' => $profile->key,
            ], [
                'profile_hospital_id' => Types::INTEGER,
                'profile_key' => Types::STRING,
            ]),
        };
    }

    /**
     * @return array{name: string, public_id: string}|null
     */
    private function hospital(int $hospitalId): ?array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT name, public_id::text AS public_id FROM hospital WHERE id = :id',
            ['id' => $hospitalId],
            ['id' => Types::INTEGER],
        );
        if (false === $row) {
            return null;
        }

        return [
            'name' => (string) $row['name'],
            'public_id' => (string) $row['public_id'],
        ];
    }

    /**
     * @param array<string, mixed> $params
     * @param array<string, mixed> $types
     * @param list<int>            $eventIds
     *
     * @return array{
     *     eventCount: int,
     *     usableEventCount: int,
     *     medianMinutes: ?float,
     *     q1Minutes: ?float,
     *     q3Minutes: ?float,
     *     meanMinutes: ?float,
     *     individualMinutes: list<float>
     * }
     */
    private function duration(string $base, array $params, array $types, ClosureProfileRef $profile, array $eventIds): array
    {
        $speciality = ClosureProfileSql::volumePredicate($profile, true);
        [$eventParams, $eventTypes] = ClosureProfileSql::eventParams($profile, $eventIds);
        $row = $this->fetchAssociativeWithoutJit(<<<SQL
WITH {$base}
SELECT COUNT(*)::int AS event_count,
       percentile_cont(0.5) WITHIN GROUP (ORDER BY seconds) AS median_seconds,
       percentile_cont(0.25) WITHIN GROUP (ORDER BY seconds) AS q1_seconds,
       percentile_cont(0.75) WITHIN GROUP (ORDER BY seconds) AS q3_seconds,
       AVG(seconds) AS mean_seconds,
       (
           SELECT COUNT(DISTINCT h.event_id)
           FROM closure_volume_hour h
           WHERE h.event_id = ANY(:profile_event_ids)
             AND h.scope = 'speciality'
             AND h.closure_relevance <> 'none'
             AND h.quality IN ('reliable', 'limited')
             AND h.evaluable_seconds > 0
             {$speciality}
       )::int AS usable_event_count
FROM (
    SELECT event_key, SUM(EXTRACT(EPOCH FROM (segment_end - segment_start))) AS seconds
    FROM event_segments
    GROUP BY event_key
) durations
SQL, $eventParams + $params, $eventTypes + $types);
        $eventCount = false === $row ? 0 : (int) $row['event_count'];
        $individuals = [];
        if ($eventCount > 0 && $eventCount < self::QUARTILE_MINIMUM) {
            $values = $this->fetchAllAssociativeWithoutJit(<<<SQL
WITH {$base}
SELECT SUM(EXTRACT(EPOCH FROM (segment_end - segment_start))) / 60.0 AS minutes
FROM event_segments
GROUP BY event_key
ORDER BY minutes ASC
SQL, $params, $types);
            $individuals = array_map(static fn (array $value): float => (float) $value['minutes'], $values);
        }

        return [
            'eventCount' => $eventCount,
            'usableEventCount' => false === $row ? 0 : (int) $row['usable_event_count'],
            'medianMinutes' => $this->minutes($row, 'median_seconds'),
            'q1Minutes' => $this->minutes($row, 'q1_seconds'),
            'q3Minutes' => $this->minutes($row, 'q3_seconds'),
            'meanMinutes' => $this->minutes($row, 'mean_seconds'),
            'individualMinutes' => $individuals,
        ];
    }

    /**
     * @param array<string, mixed>|false $row
     */
    private function minutes(array|false $row, string $key): ?float
    {
        if (false === $row || null === $row[$key] || '' === $row[$key]) {
            return null;
        }

        return ((float) $row[$key]) / 60.0;
    }

    /**
     * @param array<string, mixed> $params
     * @param array<string, mixed> $types
     *
     * @return list<ClosureProfileCareCount>
     */
    private function careLevels(string $base, array $params, array $types): array
    {
        $rows = $this->fetchAllAssociativeWithoutJit(<<<SQL
WITH {$base}
SELECT care_level, COUNT(DISTINCT event_key)::int AS event_count
FROM valid_closures
GROUP BY care_level
ORDER BY care_level ASC
SQL, $params, $types);

        return array_map(
            static fn (array $row): ClosureProfileCareCount => new ClosureProfileCareCount((string) $row['care_level'], (int) $row['event_count']),
            $rows,
        );
    }

    /**
     * @return list<ClosureProfileMember>
     */
    private function groupMembers(ClosureProfileRef $profile): array
    {
        $rows = $this->connection->fetchAllAssociative(<<<SQL
WITH {$this->signature()}
SELECT DISTINCT s.id AS speciality_id,
       s.name AS speciality_name,
       d.id AS department_id,
       d.name AS department_name,
       cl.care_level,
       ai.reason
FROM profile_signature ps
INNER JOIN closure_analysis_interval ai ON ai.event_id = ps.event_id
INNER JOIN closure_analysis_care_level cl ON cl.analysis_interval_id = ai.id
INNER JOIN speciality s ON s.id = ai.speciality_id
INNER JOIN department d ON d.id = ai.department_id
WHERE ps.profile_key = :profile_key
  AND ai.speciality_id::text || ':' || ai.department_id::text || ':' || cl.care_level || ':' || ai.reason IN (
      SELECT token FROM profile_member_token WHERE event_id = ps.event_id
  )
ORDER BY s.name ASC, d.name ASC, cl.care_level ASC, ai.reason ASC
SQL, [
            'profile_hospital_id' => $profile->hospitalId,
            'profile_key' => $profile->key,
        ], [
            'profile_hospital_id' => Types::INTEGER,
            'profile_key' => Types::STRING,
        ]);

        return array_map($this->member(...), $rows);
    }

    /**
     * @param array<string, mixed> $params
     * @param array<string, mixed> $types
     *
     * @return list<ClosureProfileMember>
     */
    private function specialityMembers(string $base, array $params, array $types): array
    {
        $rows = $this->fetchAllAssociativeWithoutJit(<<<SQL
WITH {$base}
SELECT DISTINCT s.id AS speciality_id,
       s.name AS speciality_name,
       d.id AS department_id,
       d.name AS department_name,
       v.care_level,
       v.reason
FROM valid_closures v
INNER JOIN speciality s ON s.id = v.speciality_id
INNER JOIN department d ON d.id = v.department_id
ORDER BY s.name ASC, d.name ASC, v.care_level ASC, v.reason ASC
SQL, $params, $types);

        return array_map($this->member(...), $rows);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function member(array $row): ClosureProfileMember
    {
        return new ClosureProfileMember(
            (int) $row['speciality_id'],
            (string) $row['speciality_name'],
            (int) $row['department_id'],
            (string) $row['department_name'],
            (string) $row['care_level'],
            (string) $row['reason'],
        );
    }

    /**
     * @param list<ClosureProfileMember> $members
     */
    private function groupTitle(array $members): string
    {
        $rows = [];
        foreach ($members as $member) {
            $rows[] = [$member->specialityName, $member->departmentName, $member->careLevel, $member->reason];
        }

        return $this->labels->summarizeMembers($rows);
    }

    private function specialityName(int $specialityId): string
    {
        $name = $this->connection->fetchOne(
            'SELECT name FROM speciality WHERE id = :id',
            ['id' => $specialityId],
            ['id' => Types::INTEGER],
        );

        return \is_string($name) && '' !== $name ? $name : (string) $specialityId;
    }

    private function departmentName(int $departmentId): string
    {
        $name = $this->connection->fetchOne(
            'SELECT name FROM department WHERE id = :id',
            ['id' => $departmentId],
            ['id' => Types::INTEGER],
        );

        return \is_string($name) && '' !== $name ? $name : (string) $departmentId;
    }

    /**
     * @param array<string, mixed>       $params
     * @param array<string, mixed>       $types
     * @param list<ClosureProfileMember> $members
     *
     * @return list<ClosureProfileDepartment>
     */
    private function departments(
        ClosureProfileRef $profile,
        string $base,
        array $params,
        array $types,
        array $members,
    ): array {
        $period = $this->assignmentPeriod($params);
        if (ClosureProfileKind::Speciality !== $profile->kind || $profile->hospitalId < 1) {
            $rows = [];
            foreach ($members as $member) {
                $key = $member->specialityId.':'.$member->departmentId;
                if (isset($rows[$key])) {
                    continue;
                }
                $assignmentParams = [
                    'profile_hospital_id' => $profile->hospitalId,
                    'speciality_id' => $member->specialityId,
                    'department_id' => $member->departmentId,
                ];
                $assignmentTypes = [
                    'profile_hospital_id' => Types::INTEGER,
                    'speciality_id' => Types::INTEGER,
                    'department_id' => Types::INTEGER,
                ];
                if (isset($params['period_from'])) {
                    $assignmentParams['period_from'] = $params['period_from'];
                    $assignmentTypes['period_from'] = $types['period_from'];
                }
                if (isset($params['period_to'])) {
                    $assignmentParams['period_to'] = $params['period_to'];
                    $assignmentTypes['period_to'] = $types['period_to'];
                }
                $assigned = $profile->hospitalId > 0 && false !== $this->connection->fetchOne(<<<SQL
SELECT 1 FROM allocation a
WHERE a.hospital_id = :profile_hospital_id
  AND a.speciality_id = :speciality_id
  AND a.department_id = :department_id
  AND {$period}
  AND {$this->inProjectionSql()}
LIMIT 1
SQL, $assignmentParams, $assignmentTypes);
                $rows[$key] = new ClosureProfileDepartment(
                    $member->departmentId,
                    $member->departmentName,
                    $member->specialityName,
                    true,
                    $assigned,
                );
            }

            return array_values($rows);
        }

        $found = $this->fetchAllAssociativeWithoutJit(<<<SQL
WITH {$base},
closure_depts AS (
    SELECT DISTINCT department_id FROM valid_closures
),
assignment_depts AS (
    SELECT DISTINCT a.department_id
    FROM allocation a
    WHERE a.hospital_id = :profile_hospital_id
      AND a.speciality_id = :profile_speciality_id
      AND {$period}
      AND {$this->inProjectionSql()}
)
SELECT d.id, d.name, s.name AS speciality_name,
       d.id IN (SELECT department_id FROM closure_depts) AS from_closure,
       d.id IN (SELECT department_id FROM assignment_depts) AS from_assignment
FROM department d
INNER JOIN speciality s ON s.id = :profile_speciality_id
WHERE d.id IN (SELECT department_id FROM closure_depts)
   OR d.id IN (SELECT department_id FROM assignment_depts)
ORDER BY d.name ASC
SQL, $params, $types);

        return array_map(
            fn (array $row): ClosureProfileDepartment => new ClosureProfileDepartment(
                (int) $row['id'],
                (string) $row['name'],
                (string) $row['speciality_name'],
                $this->asBool($row['from_closure']),
                $this->asBool($row['from_assignment']),
            ),
            $found,
        );
    }

    /**
     * @param array<string, mixed> $params
     * @param array<string, mixed> $types
     */
    private function coverage(string $base, array $params, array $types): ClosureProfileCoverage
    {
        $rows = $this->fetchAllAssociativeWithoutJit(<<<SQL
WITH {$base},
span AS (
    SELECT DISTINCT event_key::bigint AS event_id, starts_at, ends_at
    FROM valid_closures
),
bounds AS (
    SELECT MIN(starts_at) AS first_at, MAX(ends_at) AS last_at FROM span
),
years AS (
    SELECT gs.year::int AS year,
           COUNT(DISTINCT s.event_id)::int AS event_count
    FROM span s
    CROSS JOIN LATERAL generate_series(
        EXTRACT(YEAR FROM s.starts_at)::int,
        GREATEST(
            EXTRACT(YEAR FROM s.starts_at)::int,
            EXTRACT(YEAR FROM (s.ends_at - INTERVAL '1 second'))::int
        )
    ) AS gs(year)
    GROUP BY gs.year
)
SELECT y.year, y.event_count, b.first_at, b.last_at
FROM years y
CROSS JOIN bounds b
ORDER BY y.year
SQL, $params, $types);
        if ([] === $rows) {
            return ClosureProfileCoverage::empty();
        }

        $counts = [];
        foreach ($rows as $row) {
            $counts[(int) $row['year']] = (int) $row['event_count'];
        }
        $first = $rows[0];

        return new ClosureProfileCoverage(
            $this->coverageDate($first['first_at']),
            $this->coverageDate($first['last_at']),
            $this->yearHeatmap($counts),
        );
    }

    /**
     * @param array<int, int> $countsByYear
     *
     * @return list<list<array{year: int, count: int, intensity: float, future: bool, hasData: bool}>>
     */
    private function yearHeatmap(array $countsByYear): array
    {
        if ([] === $countsByYear) {
            return [];
        }

        $columns = self::COVERAGE_YEAR_COLUMNS;
        $currentYear = (int) $this->clock->now()->setTimezone(new \DateTimeZone('Europe/Berlin'))->format('Y');
        $minYear = min(array_keys($countsByYear));
        $maxYear = max(array_keys($countsByYear));
        $startYear = $minYear < self::COVERAGE_YEAR_ORIGIN
            ? $minYear
            : self::COVERAGE_YEAR_ORIGIN + intdiv($minYear - self::COVERAGE_YEAR_ORIGIN, $columns) * $columns;
        $span = $maxYear - $startYear + 1;
        $remainder = $span % $columns;
        if (0 !== $remainder) {
            $maxYear += $columns - $remainder;
        }

        // Only the years shown with a count set the scale (#2080): future years are drawn empty.
        $peak = max([1, ...array_values(array_filter(
            $countsByYear,
            static fn (int $year): bool => $year <= $currentYear,
            \ARRAY_FILTER_USE_KEY,
        ))]);
        $cells = [];
        for ($year = $startYear; $year <= $maxYear; ++$year) {
            $future = $year > $currentYear;
            $count = $future ? 0 : ($countsByYear[$year] ?? 0);
            $hasData = $count > 0;
            $cells[] = [
                'year' => $year,
                'count' => $count,
                'intensity' => $hasData ? round($count / $peak, 4) : 0.0,
                'future' => $future,
                'hasData' => $hasData,
            ];
        }

        /** @var list<list<array{year: int, count: int, intensity: float, future: bool, hasData: bool}>> $rows */
        $rows = array_chunk($cells, $columns);

        return $rows;
    }

    private function coverageDate(mixed $value): ?\DateTimeImmutable
    {
        if ($value instanceof \DateTimeImmutable) {
            return $value;
        }
        if ($value instanceof \DateTimeInterface) {
            return \DateTimeImmutable::createFromInterface($value);
        }
        if (!\is_string($value) || '' === $value) {
            return null;
        }

        return new \DateTimeImmutable($value);
    }

    /**
     * @param list<int> $eventIds
     *
     * @return list<list<int>>
     */
    private function heatmap(array $eventIds): array
    {
        $rows = $this->connection->fetchAllAssociative(<<<'SQL'
SELECT EXTRACT(ISODOW FROM starts_at)::int AS weekday,
       FLOOR(EXTRACT(HOUR FROM starts_at) / 2)::int AS slot,
       COUNT(*)::int AS event_count
FROM closure_event
WHERE id = ANY(:profile_event_ids)
GROUP BY 1, 2
SQL, ['profile_event_ids' => '{'.implode(',', $eventIds).'}']);
        $matrix = array_fill(0, 7, array_fill(0, 12, 0));
        foreach ($rows as $row) {
            $weekday = (int) $row['weekday'];
            $slot = (int) $row['slot'];
            if ($weekday >= 1 && $weekday <= 7 && $slot >= 0 && $slot <= 11) {
                $matrix[$weekday - 1][$slot] = (int) $row['event_count'];
            }
        }

        return $matrix;
    }

    private function asBool(mixed $value): bool
    {
        return true === $value || 1 === $value || '1' === $value || 't' === $value || 'true' === $value;
    }

    private function signature(): string
    {
        return ClosureProfileSql::signatureCtes();
    }

    /**
     * Same allocations as the other statistics surfaces (#1790).
     */
    private function inProjectionSql(): string
    {
        return ClosureAllocationPopulationSql::inProjection('a');
    }

    /**
     * @param array<string, mixed> $params
     */
    private function assignmentPeriod(array $params): string
    {
        $parts = [];
        if (isset($params['period_from'])) {
            $parts[] = 'a.created_at >= :period_from';
        }
        if (isset($params['period_to'])) {
            $parts[] = 'a.created_at < :period_to';
        }

        return [] === $parts ? 'TRUE' : implode(' AND ', $parts);
    }
}
