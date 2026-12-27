<?php

declare(strict_types=1);

namespace App\Statistics\ClosureAnalytics\Infrastructure\Query;

use App\Statistics\ClosureAnalytics\Application\DTO\ClosureAnalyticsCriteria;
use App\Statistics\ClosureAnalytics\Application\Profile\ClosureProfileEventLinks;
use App\Statistics\ClosureAnalytics\Application\Profile\ClosureProfileLabels;
use App\Statistics\ClosureAnalytics\Application\Profile\ClosureProfilePackedMembersParser;
use App\Statistics\ClosureAnalytics\Application\Profile\ClosureProfileSpecialityLink;
use App\Statistics\ClosureAnalytics\Application\Profile\ClosureRecurringProfileRow;
use App\Statistics\ClosureAnalytics\Application\Profile\ClosureRecurringProfileTableQuery;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;

/** The recurring profiles and the profile links of one event. */
final readonly class ClosureProfileListQuery
{
    public function __construct(
        private Connection $connection,
        private ClosureProfileGroupUnitRedundancy $groupUnitRedundancy,
        private ClosureProfilePackedMembersParser $packedMembersParser,
        private ClosureProfileLabels $labels,
    ) {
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

    private function signature(): string
    {
        return ClosureProfileSql::signatureCtes();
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
}
