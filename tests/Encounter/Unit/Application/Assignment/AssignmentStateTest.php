<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Unit\Application\Assignment;

use App\Encounter\Application\Assignment\AssignmentState;
use App\Encounter\Contract\Assignment\AssignmentCandidate;
use App\Encounter\Contract\Assignment\AssignmentKind;
use App\Encounter\Contract\Assignment\AssignmentResult;
use App\Encounter\Contract\Assignment\CandidateReason;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The assignment state a reviewer saw: kind and candidate set, compared without order and reasons.
 */
final class AssignmentStateTest extends TestCase
{
    /**
     * @param list<int> $candidates
     */
    #[DataProvider('candidateSets')]
    public function testCandidatesAreComparedAsAnUnorderedSet(array $candidates, bool $expected): void
    {
        $seen = new AssignmentState(AssignmentKind::Ambiguous, [7, 3]);

        $equals = $seen->equals(new AssignmentState(AssignmentKind::Ambiguous, $candidates));

        self::assertSame($expected, $equals);
    }

    /**
     * @return iterable<string, array{list<int>, bool}>
     */
    public static function candidateSets(): iterable
    {
        yield 'same candidates in another order' => [[3, 7], true];
        yield 'same candidates with a duplicate' => [[3, 7, 3], true];
        yield 'one candidate more' => [[3, 7, 9], false];
        yield 'one candidate less' => [[3], false];
    }

    public function testTheKindIsPartOfTheState(): void
    {
        $seen = new AssignmentState(AssignmentKind::Ambiguous, [3, 7]);

        $equals = $seen->equals(new AssignmentState(AssignmentKind::Contradictory, [7, 3]));

        self::assertFalse($equals);
    }

    public function testReasonsAreNotCompared(): void
    {
        $result = AssignmentResult::contradictory([new AssignmentCandidate(7, CandidateReason::Allocation), new AssignmentCandidate(3, CandidateReason::CaseKey)]);
        $stored = AssignmentState::stored(AssignmentKind::Contradictory, [
            ['encounter_id' => 3, 'reason' => 'allocation'],
            ['encounter_id' => 7, 'reason' => 'case_key'],
        ]);

        $equals = AssignmentState::of($result)->equals($stored);

        self::assertTrue($equals);
    }

    public function testTheFormCarriesSortedIds(): void
    {
        $state = new AssignmentState(AssignmentKind::Ambiguous, [12, 4, 9]);

        $list = $state->encounterIdList();

        self::assertSame('4,9,12', $list);
    }

    public function testTheFormIdsAreReadBackAsTheSameState(): void
    {
        $state = new AssignmentState(AssignmentKind::Ambiguous, [12, 4, 9]);

        $read = AssignmentState::fromForm('ambiguous', '4,9,12');

        self::assertNotNull($read);
        self::assertTrue($state->equals($read));
    }

    #[DataProvider('malformedFormStates')]
    public function testOnlyWellFormedConflictStatesAreReadFromAForm(string $kind, string $ids): void
    {
        $read = AssignmentState::fromForm($kind, $ids);

        self::assertNull($read);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function malformedFormStates(): iterable
    {
        yield 'assigned is no conflict' => ['assigned', '4'];
        yield 'no candidate is no conflict' => ['no_candidate', ''];
        yield 'unknown kind' => ['unknown', '4'];
        yield 'id not a number' => ['ambiguous', '4,x'];
        yield 'negative id' => ['ambiguous', '4,-1'];
    }
}
