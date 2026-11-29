<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Unit\Application\Assignment;

use App\Encounter\Application\Assignment\AssignmentClassifier;
use App\Encounter\Contract\Assignment\AssignmentCandidate;
use App\Encounter\Contract\Assignment\AssignmentResult;
use App\Encounter\Contract\Assignment\CandidateReason;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The assignment rule of ADR 037 on given candidates: encounter 1 is the allocation's encounter, 2 and 3 share a
 * case pseudonym.
 */
final class AssignmentClassifierTest extends TestCase
{
    /**
     * @param list<int> $byCaseKey
     */
    #[DataProvider('candidates')]
    public function testTheCandidatesDecideTheResult(?int $byAllocation, array $byCaseKey, AssignmentResult $expected): void
    {
        $result = AssignmentClassifier::classify($byAllocation, $byCaseKey);

        self::assertEquals($expected, $result);
    }

    /**
     * @return iterable<string, array{?int, list<int>, AssignmentResult}>
     */
    public static function candidates(): iterable
    {
        yield 'no allocation, no case-key match' => [null, [], AssignmentResult::noCandidate()];
        yield 'no allocation, one case-key match' => [null, [2], AssignmentResult::assigned(new AssignmentCandidate(2, CandidateReason::CaseKey))];
        yield 'no allocation, several case-key matches' => [null, [2, 3], AssignmentResult::ambiguous([
            new AssignmentCandidate(2, CandidateReason::CaseKey),
            new AssignmentCandidate(3, CandidateReason::CaseKey),
        ])];
        yield 'allocation, no case-key match' => [1, [], AssignmentResult::assigned(new AssignmentCandidate(1, CandidateReason::Allocation))];
        yield 'allocation agreeing with the only case-key match' => [1, [1], AssignmentResult::assigned(new AssignmentCandidate(1, CandidateReason::Allocation))];
        yield 'allocation among several case-key matches' => [2, [2, 3], AssignmentResult::assigned(new AssignmentCandidate(2, CandidateReason::Allocation))];
        yield 'allocation and case key elsewhere: allocation first, then the case-key matches in order' => [1, [2, 3], AssignmentResult::contradictory([
            new AssignmentCandidate(1, CandidateReason::Allocation),
            new AssignmentCandidate(2, CandidateReason::CaseKey),
            new AssignmentCandidate(3, CandidateReason::CaseKey),
        ])];
        yield 'allocation and a single case-key match elsewhere' => [1, [2], AssignmentResult::contradictory([
            new AssignmentCandidate(1, CandidateReason::Allocation),
            new AssignmentCandidate(2, CandidateReason::CaseKey),
        ])];
    }
}
