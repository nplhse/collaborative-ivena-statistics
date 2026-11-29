<?php

declare(strict_types=1);

namespace App\Encounter\Application\Assignment;

use App\Encounter\Contract\Assignment\AssignmentCandidate;
use App\Encounter\Contract\Assignment\AssignmentResult;
use App\Encounter\Contract\Assignment\CandidateReason;

/**
 * The assignment rule of ADR 037 on the candidates found for a record. The allocation is the primary anchor: it
 * decides when the pseudonym finds nothing or agrees with it; a pseudonym pointing elsewhere is a contradiction.
 * Without allocation, exactly one pseudonym match decides; several are ambiguous.
 */
final readonly class AssignmentClassifier
{
    /**
     * @param ?int      $byAllocation the encounter the allocation is effectively assigned to
     * @param list<int> $byCaseKey    the encounters with the case pseudonym, in id order
     */
    public static function classify(?int $byAllocation, array $byCaseKey): AssignmentResult
    {
        if (null !== $byAllocation) {
            $allocationCandidate = new AssignmentCandidate($byAllocation, CandidateReason::Allocation);
            if ([] === $byCaseKey || \in_array($byAllocation, $byCaseKey, true)) {
                return AssignmentResult::assigned($allocationCandidate);
            }

            return AssignmentResult::contradictory([
                $allocationCandidate,
                ...self::caseKeyCandidates($byCaseKey),
            ]);
        }

        return match (\count($byCaseKey)) {
            0 => AssignmentResult::noCandidate(),
            1 => AssignmentResult::assigned(new AssignmentCandidate($byCaseKey[0], CandidateReason::CaseKey)),
            default => AssignmentResult::ambiguous(self::caseKeyCandidates($byCaseKey)),
        };
    }

    /**
     * @param list<int> $encounterIds
     *
     * @return list<AssignmentCandidate>
     */
    private static function caseKeyCandidates(array $encounterIds): array
    {
        return array_map(static fn (int $id): AssignmentCandidate => new AssignmentCandidate($id, CandidateReason::CaseKey), $encounterIds);
    }
}
