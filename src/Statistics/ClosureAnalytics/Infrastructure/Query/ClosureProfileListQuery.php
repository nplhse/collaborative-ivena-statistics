<?php

declare(strict_types=1);

namespace App\Statistics\ClosureAnalytics\Infrastructure\Query;

use App\Statistics\ClosureAnalytics\Application\DTO\ClosureAnalyticsCriteria;
use App\Statistics\ClosureAnalytics\Application\Profile\ClosureProfileEventLinks;
use App\Statistics\ClosureAnalytics\Application\Profile\ClosureProfileKind;
use App\Statistics\ClosureAnalytics\Application\Profile\ClosureProfileLabels;
use App\Statistics\ClosureAnalytics\Application\Profile\ClosureProfileListItem;
use App\Statistics\ClosureAnalytics\Application\Profile\ClosureProfileOverview;
use App\Statistics\ClosureAnalytics\Application\Profile\ClosureProfilePackedMembersParser;
use App\Statistics\ClosureAnalytics\Application\Profile\ClosureProfileSpecialityLink;
use App\Statistics\ClosureAnalytics\Application\Profile\ClosureRecurringProfileRow;
use App\Statistics\ClosureAnalytics\Application\Profile\ClosureRecurringProfileTableQuery;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;

/** Lists of closure profiles: the overview, the recurring profiles and the links of one event. */
final readonly class ClosureProfileListQuery
{
    private const int OVERVIEW_LIMIT = 8;

    public function __construct(
        private Connection $connection,
        private ClosureProfileGroupUnitRedundancy $groupUnitRedundancy,
        private ClosureProfilePackedMembersParser $packedMembersParser,
        private ClosureProfileLabels $labels,
    ) {
    }

    public function overview(ClosureAnalyticsCriteria $criteria): ClosureProfileOverview
    {
        if ([] === ($criteria->scope->hospitalIds ?? [])) {
            return new ClosureProfileOverview([], []);
        }

        [$base, $params, $types] = ClosureTemporalSql::base($criteria);

        $groups = $this->nonRedundantGroupItems($criteria, $base, $params, $types, self::OVERVIEW_LIMIT);

        $specialityRows = $this->connection->fetchAllAssociative(<<<SQL
WITH {$base}
SELECT v.hospital_id,
       h.name AS hospital_name,
       v.speciality_id,
       s.name AS title,
       COUNT(DISTINCT v.event_key)::int AS event_count
FROM valid_closures v
INNER JOIN hospital h ON h.id = v.hospital_id
INNER JOIN speciality s ON s.id = v.speciality_id
GROUP BY v.hospital_id, h.name, v.speciality_id, s.name
ORDER BY COUNT(DISTINCT v.event_key) DESC, s.name ASC, h.name ASC
LIMIT {$this->limit()}
SQL, $params, $types);

        $specialities = array_map($this->specialityItem(...), $specialityRows);
        if (\count($specialities) < self::OVERVIEW_LIMIT) {
            $specialities = $this->appendAssignmentSpecialities($criteria, $params, $types, $specialities);
        }

        return new ClosureProfileOverview(
            $groups,
            $specialities,
        );
    }

    /**
     * All recurring profiles that match the search, sorted for the table.
     *
     * Rows are grouped, filtered and sorted in PHP, so the whole list is built
     * anyway; callers page it themselves and take the total from the same list.
     *
     * @return list<ClosureRecurringProfileRow>
     */
    public function recurringGroupRows(
        ClosureAnalyticsCriteria $criteria,
        ClosureRecurringProfileTableQuery $tableQuery,
    ): array {
        if ([] === ($criteria->scope->hospitalIds ?? [])) {
            return [];
        }

        [$base, $params, $types] = ClosureTemporalSql::base($criteria);
        $redundant = $this->groupUnitRedundancy->redundantGroupKeys($criteria);

        $search = trim($tableQuery->profileQ);
        if ('' !== $search) {
            $params['profile_q'] = '%'.$search.'%';
            $types['profile_q'] = Types::STRING;
            $searchSql = 'WHERE g.hospital_name ILIKE :profile_q OR g.members ILIKE :profile_q';
        } else {
            $searchSql = '';
        }

        $groupedSql = $this->recurringGroupsGroupedSql($base);
        $groupRows = $this->connection->fetchAllAssociative(<<<SQL
WITH {$groupedSql}
SELECT g.hospital_id,
       g.hospital_name,
       g.profile_key,
       g.members,
       g.event_count
FROM grouped g
{$searchSql}
SQL, $params, $types);

        $rows = [];
        foreach ($groupRows as $row) {
            $hospitalId = (int) $row['hospital_id'];
            $profileKey = (string) $row['profile_key'];
            if (isset($redundant[$hospitalId.':'.$profileKey])) {
                continue;
            }
            $rows[] = $this->recurringProfileRow($row);
        }

        usort($rows, fn (ClosureRecurringProfileRow $left, ClosureRecurringProfileRow $right): int => $this->compareRecurringProfileRows(
            $left,
            $right,
            $tableQuery->sortBy,
            $tableQuery->orderBy,
        ));

        return $rows;
    }

    public function linksForEvent(
        int $eventId,
        int $hospitalId,
        ?ClosureAnalyticsCriteria $criteria = null,
    ): ClosureProfileEventLinks {
        $params = [
            'profile_hospital_id' => $hospitalId,
            'event_id' => $eventId,
        ];
        $types = [
            'profile_hospital_id' => Types::INTEGER,
            'event_id' => Types::INTEGER,
        ];
        $group = $this->connection->fetchAssociative(<<<SQL
WITH {$this->signature()}
SELECT ps.profile_key,
       string_agg(
           DISTINCT s.name || E'\x1f' || d.name || E'\x1f' || cl.care_level || E'\x1f' || ai.reason,
           E'\x1e' ORDER BY s.name || E'\x1f' || d.name || E'\x1f' || cl.care_level || E'\x1f' || ai.reason
       ) AS members
FROM profile_signature ps
INNER JOIN closure_analysis_interval ai ON ai.event_id = ps.event_id AND ai.hospital_id = ps.hospital_id
INNER JOIN closure_analysis_care_level cl ON cl.analysis_interval_id = ai.id
INNER JOIN speciality s ON s.id = ai.speciality_id
INNER JOIN department d ON d.id = ai.department_id
WHERE ps.event_id = :event_id
GROUP BY ps.profile_key
SQL, $params, $types);
        $groupKey = \is_array($group) ? $group['profile_key'] : null;
        if (\is_string($groupKey) && '' !== $groupKey && $criteria instanceof ClosureAnalyticsCriteria) {
            if (null !== $this->groupUnitRedundancy->redundantUnitForGroup($criteria, $hospitalId, $groupKey)) {
                $groupKey = null;
            }
        }

        $rows = $this->connection->fetchAllAssociative(<<<'SQL'
SELECT DISTINCT s.id, s.name
FROM closure_analysis_interval ai
INNER JOIN speciality s ON s.id = ai.speciality_id
WHERE ai.event_id = :event_id AND ai.hospital_id = :profile_hospital_id
ORDER BY s.name ASC, s.id ASC
SQL, $params, $types);

        return new ClosureProfileEventLinks(
            $hospitalId,
            \is_string($groupKey) && '' !== $groupKey ? $groupKey : null,
            array_map(
                static fn (array $row): ClosureProfileSpecialityLink => new ClosureProfileSpecialityLink((int) $row['id'], (string) $row['name']),
                $rows,
            ),
            \is_array($group) ? $this->labels->labelFromPacked((string) $group['members']) : '',
        );
    }

    private function compareRecurringProfileRows(
        ClosureRecurringProfileRow $left,
        ClosureRecurringProfileRow $right,
        string $sortBy,
        string $orderBy,
    ): int {
        $direction = 'asc' === strtolower($orderBy) ? 1 : -1;
        $compare = match ($sortBy) {
            'hospital' => [$left->hospitalName, $right->hospitalName],
            'configuration' => [implode(', ', $left->specialities), implode(', ', $right->specialities)],
            default => [$left->eventCount, $right->eventCount],
        };

        if ($compare[0] === $compare[1]) {
            return $left->hospitalName <=> $right->hospitalName ?: $left->profileKey <=> $right->profileKey;
        }

        return ($compare[0] <=> $compare[1]) * $direction;
    }

    /**
     * @param array<string, mixed>         $params
     * @param array<string, mixed>         $types
     * @param list<ClosureProfileListItem> $specialities
     *
     * @return list<ClosureProfileListItem>
     */
    private function appendAssignmentSpecialities(
        ClosureAnalyticsCriteria $criteria,
        array $params,
        array $types,
        array $specialities,
    ): array {
        $known = [];
        foreach ($specialities as $item) {
            $known[$item->hospitalId.':'.$item->key] = true;
        }
        $hospitals = $criteria->scope->hospitalIds;
        if (!\is_array($hospitals) || [] === $hospitals) {
            return $specialities;
        }
        $params['assignment_hospital_ids'] = $hospitals;
        $types['assignment_hospital_ids'] = ArrayParameterType::INTEGER;
        $period = ClosureProfileSql::assignmentPeriod($params);
        $remaining = self::OVERVIEW_LIMIT - \count($specialities);
        $rows = $this->connection->fetchAllAssociative(<<<SQL
SELECT a.hospital_id, h.name AS hospital_name, a.speciality_id, s.name AS title
FROM allocation a
INNER JOIN hospital h ON h.id = a.hospital_id
INNER JOIN speciality s ON s.id = a.speciality_id
WHERE a.hospital_id IN (:assignment_hospital_ids)
  AND {$period}
  AND {$this->inProjectionSql()}
GROUP BY a.hospital_id, h.name, a.speciality_id, s.name
ORDER BY s.name ASC, h.name ASC
LIMIT {$remaining}
SQL, $params, $types);
        foreach ($rows as $row) {
            $key = ((int) $row['hospital_id']).':'.((int) $row['speciality_id']);
            if (isset($known[$key])) {
                continue;
            }
            $specialities[] = new ClosureProfileListItem(
                ClosureProfileKind::Speciality,
                (int) $row['hospital_id'],
                (string) $row['hospital_name'],
                (string) (int) $row['speciality_id'],
                (string) $row['title'],
                0,
            );
            if (\count($specialities) >= self::OVERVIEW_LIMIT) {
                break;
            }
        }

        return $specialities;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function groupItem(array $row): ClosureProfileListItem
    {
        return new ClosureProfileListItem(
            ClosureProfileKind::Group,
            (int) $row['hospital_id'],
            (string) $row['hospital_name'],
            (string) $row['profile_key'],
            $this->labels->labelFromPacked((string) ($row['members'] ?? '')),
            (int) $row['event_count'],
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    private function specialityItem(array $row): ClosureProfileListItem
    {
        return new ClosureProfileListItem(
            ClosureProfileKind::Speciality,
            (int) $row['hospital_id'],
            (string) $row['hospital_name'],
            (string) (int) $row['speciality_id'],
            (string) $row['title'],
            (int) $row['event_count'],
        );
    }

    private function signature(): string
    {
        return ClosureProfileSql::signatureCtes();
    }

    private function limit(): int
    {
        return self::OVERVIEW_LIMIT;
    }

    /**
     * @param array<string, mixed> $params
     * @param array<string, mixed> $types
     *
     * @return list<ClosureProfileListItem>
     */
    private function nonRedundantGroupItems(
        ClosureAnalyticsCriteria $criteria,
        string $base,
        array $params,
        array $types,
        ?int $limit,
    ): array {
        $limitSql = null === $limit ? '' : 'LIMIT '.$limit;
        $groupRows = $this->connection->fetchAllAssociative(<<<SQL
WITH {$base},
period_events AS (
    SELECT DISTINCT event_key::bigint AS event_id, hospital_id
    FROM valid_closures
),
overview_token AS (
    SELECT pe.event_id,
           pe.hospital_id,
           ai.speciality_id::text || ':' || ai.department_id::text || ':' || cl.care_level || ':' || ai.reason AS token,
           s.name AS speciality_name,
           d.name AS department_name,
           cl.care_level,
           ai.reason
    FROM period_events pe
    INNER JOIN closure_analysis_interval ai ON ai.event_id = pe.event_id AND ai.hospital_id = pe.hospital_id
    INNER JOIN closure_analysis_care_level cl ON cl.analysis_interval_id = ai.id
    INNER JOIN speciality s ON s.id = ai.speciality_id
    INNER JOIN department d ON d.id = ai.department_id
),
overview_signature AS (
    SELECT event_id,
           hospital_id,
           md5(string_agg(DISTINCT token, ',' ORDER BY token)) AS profile_key,
           string_agg(
               DISTINCT speciality_name || E'\x1f' || department_name || E'\x1f' || care_level || E'\x1f' || reason,
               E'\x1e' ORDER BY speciality_name || E'\x1f' || department_name || E'\x1f' || care_level || E'\x1f' || reason
           ) AS members
    FROM overview_token
    GROUP BY event_id, hospital_id
)
SELECT os.hospital_id,
       h.name AS hospital_name,
       os.profile_key,
       MIN(os.members) AS members,
       COUNT(*)::int AS event_count
FROM overview_signature os
INNER JOIN hospital h ON h.id = os.hospital_id
GROUP BY os.hospital_id, h.name, os.profile_key
ORDER BY COUNT(*) DESC, MIN(os.members) ASC, h.name ASC
{$limitSql}
SQL, $params, $types);

        $redundant = $this->groupUnitRedundancy->redundantGroupKeys($criteria);
        $groups = [];
        foreach ($groupRows as $row) {
            $hospitalId = (int) $row['hospital_id'];
            $profileKey = (string) $row['profile_key'];
            if (isset($redundant[$hospitalId.':'.$profileKey])) {
                continue;
            }
            $groups[] = $this->groupItem($row);
        }

        return $groups;
    }

    private function recurringGroupsGroupedSql(string $base): string
    {
        return <<<SQL
{$base},
period_events AS (
    SELECT DISTINCT event_key::bigint AS event_id, hospital_id
    FROM valid_closures
),
overview_token AS (
    SELECT pe.event_id,
           pe.hospital_id,
           ai.speciality_id::text || ':' || ai.department_id::text || ':' || cl.care_level || ':' || ai.reason AS token,
           s.name AS speciality_name,
           d.name AS department_name,
           cl.care_level,
           ai.reason
    FROM period_events pe
    INNER JOIN closure_analysis_interval ai ON ai.event_id = pe.event_id AND ai.hospital_id = pe.hospital_id
    INNER JOIN closure_analysis_care_level cl ON cl.analysis_interval_id = ai.id
    INNER JOIN speciality s ON s.id = ai.speciality_id
    INNER JOIN department d ON d.id = ai.department_id
),
overview_signature AS (
    SELECT event_id,
           hospital_id,
           md5(string_agg(DISTINCT token, ',' ORDER BY token)) AS profile_key,
           string_agg(
               DISTINCT speciality_name || E'\x1f' || department_name || E'\x1f' || care_level || E'\x1f' || reason,
               E'\x1e' ORDER BY speciality_name || E'\x1f' || department_name || E'\x1f' || care_level || E'\x1f' || reason
           ) AS members
    FROM overview_token
    GROUP BY event_id, hospital_id
),
grouped AS (
    SELECT os.hospital_id,
           h.name AS hospital_name,
           os.profile_key,
           MIN(os.members) AS members,
           COUNT(*)::int AS event_count
    FROM overview_signature os
    INNER JOIN hospital h ON h.id = os.hospital_id
    GROUP BY os.hospital_id, h.name, os.profile_key
)
SQL;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function recurringProfileRow(array $row): ClosureRecurringProfileRow
    {
        $members = $this->packedMembersParser->parse((string) ($row['members'] ?? ''));
        $specialities = [];
        $departments = [];
        $careLevels = [];
        $reasons = [];
        foreach ($members as $member) {
            $specialities[$member->specialityName] = $member->specialityName;
            $departments[$member->departmentName] = $member->departmentName;
            $careLevels[$member->careLevel] = $member->careLevel;
            $reasons[$member->reason] = $member->reason;
        }

        return new ClosureRecurringProfileRow(
            (int) $row['hospital_id'],
            (string) $row['hospital_name'],
            (string) $row['profile_key'],
            (int) $row['event_count'],
            $members,
            array_values($specialities),
            array_values($departments),
            array_values($careLevels),
            array_values($reasons),
        );
    }

    /**
     * Same allocations as the other statistics surfaces (#1790).
     */
    private function inProjectionSql(): string
    {
        return ClosureAllocationPopulationSql::inProjection('a');
    }
}
