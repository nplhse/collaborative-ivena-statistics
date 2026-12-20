<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Infrastructure\Query;

use App\Encounter\Domain\Enum\Gender;
use Cois\Plugin\EdVisit\Application\Contract\MatchCandidateReaderInterface;
use Cois\Plugin\EdVisit\Application\Matching\MatchingAllocation;
use Cois\Plugin\EdVisit\Application\Matching\MatchingEncounter;
use Cois\Plugin\EdVisit\Domain\Enum\ArrivalMode;
use Cois\Plugin\EdVisit\Domain\Enum\ArrivalRoute;
use Cois\Plugin\EdVisit\Domain\Enum\MatchStatus;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;

/**
 * Reads what the matcher compares (ADR 030): allocations and visits of one hospital and the existing
 * links and decisions that touch them. The normalized indication (PZC) and the MTS diagram are read for the
 * plausibility bonus of pass 2 only (matcher 1.2.0, ADR 033).
 */
final readonly class MatchInputQuery implements MatchCandidateReaderInterface
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * Allocations with IVENA arrival in [from, to).
     *
     * @return list<MatchingAllocation>
     */
    #[\Override]
    public function allocations(int $hospitalId, \DateTimeImmutable $from, \DateTimeImmutable $to, ?int $ignoreImportId): array
    {
        /** @var list<array{id: int|string, arrival_at: string, gender: string, age: int|string, is_with_physician: bool, is_work_accident: bool, pzc: int|string|null}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            <<<'SQL'
SELECT a.id, a.arrival_at, a.gender, a.age, a.is_with_physician, a.is_work_accident, n.code AS pzc
FROM allocation a
LEFT JOIN indication_normalized n ON n.id = a.indication_normalized_id
WHERE a.hospital_id = :hospital
  AND a.arrival_at >= :from AND a.arrival_at < :to
  AND a.import_id <> :ignore
ORDER BY a.id
SQL,
            ['hospital' => $hospitalId, 'from' => $from, 'to' => $to, 'ignore' => $ignoreImportId ?? 0],
            ['hospital' => Types::INTEGER, 'from' => Types::DATETIME_IMMUTABLE, 'to' => Types::DATETIME_IMMUTABLE, 'ignore' => Types::INTEGER],
        );

        return array_map(static fn (array $row): MatchingAllocation => new MatchingAllocation(
            id: (int) $row['id'],
            arrivalAt: new \DateTimeImmutable($row['arrival_at']),
            gender: $row['gender'],
            age: (int) $row['age'],
            withPhysician: (bool) $row['is_with_physician'],
            workAccident: (bool) $row['is_work_accident'],
            pzc: null === $row['pzc'] ? null : (int) $row['pzc'],
        ), $rows);
    }

    /**
     * One allocation of the hospital, or null (match review, #1054).
     */
    #[\Override]
    public function allocation(int $hospitalId, int $allocationId): ?MatchingAllocation
    {
        $arrivalAt = $this->connection->fetchOne(
            'SELECT arrival_at FROM allocation WHERE id = :id AND hospital_id = :hospital',
            ['id' => $allocationId, 'hospital' => $hospitalId],
            ['id' => Types::INTEGER, 'hospital' => Types::INTEGER],
        );
        if (!\is_string($arrivalAt)) {
            return null;
        }

        $from = new \DateTimeImmutable($arrivalAt);
        foreach ($this->allocations($hospitalId, $from, $from->modify('+1 second'), null) as $allocation) {
            if ($allocation->id === $allocationId) {
                return $allocation;
            }
        }

        return null;
    }

    /**
     * One visit of the hospital, or null (match validation, #1057).
     */
    #[\Override]
    public function encounter(int $hospitalId, int $encounterId): ?MatchingEncounter
    {
        $anchorAt = $this->connection->fetchOne(
            'SELECT COALESCE(ed_admission_at, first_assessment_contact_at) FROM ed_visit WHERE encounter_id = :id AND hospital_id = :hospital',
            ['id' => $encounterId, 'hospital' => $hospitalId],
            ['id' => Types::INTEGER, 'hospital' => Types::INTEGER],
        );
        if (!\is_string($anchorAt)) {
            return null;
        }

        $at = new \DateTimeImmutable($anchorAt);
        foreach ($this->encounters($hospitalId, $at, $at, null) as $encounter) {
            if ($encounter->id === $encounterId) {
                return $encounter;
            }
        }

        return null;
    }

    /**
     * Visits whose matching anchor (ED admission, else first assessment contact) lies in [from, to].
     *
     * @return list<MatchingEncounter>
     */
    #[\Override]
    public function encounters(int $hospitalId, \DateTimeImmutable $from, \DateTimeImmutable $to, ?int $ignoreImportId): array
    {
        // The fingerprint anchor (anchor_at, indexed) is the first assessment contact when there is one;
        // the ED admission lies before it, so a margin of one day keeps the index useful.
        /** @var list<array{id: int|string, ed_admission_at: ?string, first_assessment_contact_at: ?string, gender: string, age: int|string, arrival_mode: ?string, arrival_route: string, work_accident: ?bool, mts_diagram: ?string}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            <<<'SQL'
SELECT e.id, v.ed_admission_at, v.first_assessment_contact_at, e.gender, e.age, v.arrival_mode, v.arrival_route, v.work_accident, v.mts_diagram
FROM encounter e
JOIN ed_visit v ON v.encounter_id = e.id
WHERE e.hospital_id = :hospital
  AND e.anchor_at BETWEEN CAST(:from AS TIMESTAMP) - INTERVAL '1 day' AND CAST(:to AS TIMESTAMP) + INTERVAL '1 day'
  AND COALESCE(v.ed_admission_at, v.first_assessment_contact_at) BETWEEN :from AND :to
  AND v.import_id <> :ignore
ORDER BY e.id
SQL,
            ['hospital' => $hospitalId, 'from' => $from, 'to' => $to, 'ignore' => $ignoreImportId ?? 0],
            ['hospital' => Types::INTEGER, 'from' => Types::DATETIME_IMMUTABLE, 'to' => Types::DATETIME_IMMUTABLE, 'ignore' => Types::INTEGER],
        );

        $encounters = [];
        foreach ($rows as $row) {
            $anchor = MatchingEncounter::anchorOf(
                null === $row['ed_admission_at'] ? null : new \DateTimeImmutable($row['ed_admission_at']),
                null === $row['first_assessment_contact_at'] ? null : new \DateTimeImmutable($row['first_assessment_contact_at']),
            );
            if (null === $anchor) {
                continue;
            }

            $encounters[] = new MatchingEncounter(
                id: (int) $row['id'],
                anchorAt: $anchor[0],
                anchorSource: $anchor[1],
                gender: Gender::from($row['gender']),
                age: (int) $row['age'],
                arrivalMode: null === $row['arrival_mode'] ? null : ArrivalMode::from($row['arrival_mode']),
                arrivalRoute: ArrivalRoute::from($row['arrival_route']),
                workAccident: $row['work_accident'],
                mtsDiagram: $row['mts_diagram'],
            );
        }

        return $encounters;
    }

    /**
     * Effective assignments (both sides reserved) and rejected pairs touching the given allocations or visits.
     * The effective assignment is `encounter.allocation_id` (#1300): it also reserves an allocation whose
     * encounter has no ED matching history any more (its ED visit was deleted). A proposal marked "previously
     * confirmed" (ADR 050) reserves both sides too.
     *
     * @param list<int> $allocationIds
     * @param list<int> $encounterIds
     *
     * @return array{reservedAllocations: array<int, true>, reservedEncounters: array<int, true>, rejectedPairs: array<string, true>}
     */
    public function existingDecisions(array $allocationIds, array $encounterIds): array
    {
        $state = ['reservedAllocations' => [], 'reservedEncounters' => [], 'rejectedPairs' => []];
        if ([] === $allocationIds && [] === $encounterIds) {
            return $state;
        }

        /** @var list<array{allocation_id: int|string, encounter_id: int|string, status: string}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            // Proposals marked "previously confirmed" (ADR 050) reserve both sides like a link until a person decides.
            'SELECT allocation_id, encounter_id, status FROM encounter_match WHERE (status IN (:statuses) OR previously_confirmed) AND (allocation_id IN (:allocations) OR encounter_id IN (:encounters))',
            [
                'statuses' => [MatchStatus::AutoAccepted->value, MatchStatus::Confirmed->value, MatchStatus::Rejected->value],
                'allocations' => [] === $allocationIds ? [0] : $allocationIds,
                'encounters' => [] === $encounterIds ? [0] : $encounterIds,
            ],
            ['statuses' => ArrayParameterType::STRING, 'allocations' => ArrayParameterType::INTEGER, 'encounters' => ArrayParameterType::INTEGER],
        );

        foreach ($rows as $row) {
            $allocationId = (int) $row['allocation_id'];
            $encounterId = (int) $row['encounter_id'];
            if (MatchStatus::Rejected->value === $row['status']) {
                $state['rejectedPairs'][$allocationId.':'.$encounterId] = true;

                continue;
            }

            $state['reservedAllocations'][$allocationId] = true;
            $state['reservedEncounters'][$encounterId] = true;
        }

        /** @var list<array{id: int|string, allocation_id: int|string}> $assigned */
        $assigned = $this->connection->fetchAllAssociative(
            'SELECT id, allocation_id FROM encounter WHERE allocation_id IS NOT NULL AND (allocation_id IN (:allocations) OR id IN (:encounters))',
            [
                'allocations' => [] === $allocationIds ? [0] : $allocationIds,
                'encounters' => [] === $encounterIds ? [0] : $encounterIds,
            ],
            ['allocations' => ArrayParameterType::INTEGER, 'encounters' => ArrayParameterType::INTEGER],
        );
        foreach ($assigned as $row) {
            $state['reservedAllocations'][(int) $row['allocation_id']] = true;
            $state['reservedEncounters'][(int) $row['id']] = true;
        }

        return $state;
    }
}
