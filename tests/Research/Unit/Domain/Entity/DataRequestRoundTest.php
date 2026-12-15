<?php

declare(strict_types=1);

namespace App\Tests\Research\Unit\Domain\Entity;

use App\Research\Domain\Entity\DataRequest;
use App\Research\Domain\Enum\RoundKind;
use App\Research\Domain\Enum\RoundOutcome;
use App\Research\Domain\Enum\VoteChoice;
use App\Research\Domain\Exception\DataRequestException;
use App\Research\Domain\ValueObject\DataRequestContent;
use App\User\Domain\Entity\User;
use PHPUnit\Framework\TestCase;

/**
 * Guards of rounds, votes and exclusions on a data extract request (ADR 045).
 */
final class DataRequestRoundTest extends TestCase
{
    public function testARoundRecordsWhoOpenedIt(): void
    {
        [$request, [$opener]] = $this->submitted();

        $round = $request->openRound(RoundKind::Initial, [1, 2], $opener, new \DateTimeImmutable('2026-12-01 09:00'), new \DateTimeImmutable('2026-12-15 09:00'));

        self::assertSame($request, $round->getRequest());
        self::assertSame($opener, $round->getOpenedBy());
        self::assertEquals(new \DateTimeImmutable('2026-12-01 09:00'), $round->getOpenedAt());
    }

    public function testARoundRecordsAVoteWithItsTime(): void
    {
        [$request, [$member]] = $this->submitted();
        $round = $request->openRound(RoundKind::Initial, [1, 2], null, new \DateTimeImmutable('2026-12-01 09:00'), new \DateTimeImmutable('2026-12-15 09:00'));

        $round->castVote($member, VoteChoice::Approve, new \DateTimeImmutable('2026-12-01 10:00'));

        $vote = $round->voteOf($member);
        self::assertNotNull($vote);
        self::assertSame($round, $vote->getRound());
        self::assertEquals(new \DateTimeImmutable('2026-12-01 10:00'), $vote->getCastAt());
        self::assertEquals(new \DateTimeImmutable('2026-12-01 10:00'), $vote->getUpdatedAt());
    }

    public function testAVoteFromThePreviousRoundIsMarkedAsCarriedOver(): void
    {
        [$request, [$member]] = $this->submitted();
        $round = $request->openRound(RoundKind::AfterRevision, [1], null, new \DateTimeImmutable('2026-12-01 09:00'), new \DateTimeImmutable('2026-12-15 09:00'));

        $round->castVote($member, VoteChoice::Approve, new \DateTimeImmutable('2026-12-01 09:00'), carriedOver: true);

        self::assertTrue($round->voteOf($member)?->isCarriedOver());
    }

    public function testAChangedCarriedOverVoteIsNoLongerCarriedOver(): void
    {
        [$request, [$member]] = $this->submitted();
        $round = $request->openRound(RoundKind::AfterRevision, [1], null, new \DateTimeImmutable('2026-12-01 09:00'), new \DateTimeImmutable('2026-12-15 09:00'));
        $round->castVote($member, VoteChoice::Approve, new \DateTimeImmutable('2026-12-01 09:00'), carriedOver: true);

        $round->castVote($member, VoteChoice::Reject, new \DateTimeImmutable('2026-12-02 09:00'));

        $vote = $round->voteOf($member);
        self::assertNotNull($vote);
        self::assertFalse($vote->isCarriedOver());
        self::assertSame(VoteChoice::Reject, $vote->getChoice());
    }

    public function testAMemberWhoIsNotEligibleDoesNotVote(): void
    {
        [$request, [, $notEligible]] = $this->submitted();
        $round = $request->openRound(RoundKind::Initial, [1], null, new \DateTimeImmutable('2026-12-01 09:00'), new \DateTimeImmutable('2026-12-15 09:00'));

        $this->expectException(DataRequestException::class);
        $this->expectExceptionMessageIsOrContains('Only eligible members vote in this round.');

        $round->castVote($notEligible, VoteChoice::Approve, new \DateTimeImmutable('2026-12-01 10:00'));
    }

    public function testNobodyVotesInAClosedRound(): void
    {
        [$request, [$member]] = $this->submitted();
        $round = $request->openRound(RoundKind::Initial, [1], null, new \DateTimeImmutable('2026-12-01 09:00'), new \DateTimeImmutable('2026-12-15 09:00'));
        $round->close(RoundOutcome::Rejected, new \DateTimeImmutable('2026-12-01 10:00'));

        $this->expectException(DataRequestException::class);
        $this->expectExceptionMessageIsOrContains('The voting round is closed.');

        $round->castVote($member, VoteChoice::Approve, new \DateTimeImmutable('2026-12-01 10:00'));
    }

    public function testAClosedRoundKeepsItsMembers(): void
    {
        [$request, [$member]] = $this->submitted();
        $round = $request->openRound(RoundKind::Initial, [1], null, new \DateTimeImmutable('2026-12-01 09:00'), new \DateTimeImmutable('2026-12-15 09:00'));
        $round->close(RoundOutcome::Rejected, new \DateTimeImmutable('2026-12-01 10:00'));

        $round->removeMember($member);

        self::assertSame(1, $round->getEligibleCount());
    }

    public function testTheBoardVotesOnlyOnASubmittedVersion(): void
    {
        $draft = new DataRequest($this->user(100), $this->content(), new \DateTimeImmutable('2026-12-01 09:00'));

        $this->expectException(DataRequestException::class);
        $this->expectExceptionMessageIsOrContains('The Board votes only on a submitted version.');

        $draft->openRound(RoundKind::Initial, [2], null, new \DateTimeImmutable('2026-12-01 09:00'), new \DateTimeImmutable('2026-12-15 09:00'));
    }

    public function testARoundNeedsAnEligibleMember(): void
    {
        [$request] = $this->submitted();

        $this->expectException(DataRequestException::class);
        $this->expectExceptionMessageIsOrContains('A voting round needs at least one eligible member.');

        $request->openRound(RoundKind::Initial, [], null, new \DateTimeImmutable('2026-12-01 09:00'), new \DateTimeImmutable('2026-12-15 09:00'));
    }

    public function testOnlyOneRoundIsOpenAtATime(): void
    {
        [$request] = $this->submitted();
        $request->openRound(RoundKind::Initial, [1], null, new \DateTimeImmutable('2026-12-01 09:00'), new \DateTimeImmutable('2026-12-15 09:00'));

        $this->expectException(DataRequestException::class);
        $this->expectExceptionMessageIsOrContains('A voting round is still open.');

        $request->openRound(RoundKind::Initial, [1], null, new \DateTimeImmutable('2026-12-01 09:00'), new \DateTimeImmutable('2026-12-15 09:00'));
    }

    public function testAnExclusionRecordsTheTrimmedReasonAndWhoRecordedIt(): void
    {
        [$request, [$member]] = $this->submitted();
        $admin = $this->user(9);

        $request->exclude($member, ' Advises the applicant. ', $admin, new \DateTimeImmutable('2026-12-01 09:00'));

        $exclusion = $request->getExclusions()[0];
        self::assertSame($request, $exclusion->getRequest());
        self::assertSame($member, $exclusion->getMember());
        self::assertSame('Advises the applicant.', $exclusion->getReason());
        self::assertSame($admin, $exclusion->getRecordedBy());
        self::assertEquals(new \DateTimeImmutable('2026-12-01 09:00'), $exclusion->getRecordedAt());
    }

    public function testAMemberIsExcludedOnlyOnce(): void
    {
        [$request, [$member]] = $this->submitted();
        $request->exclude($member, 'Advises the applicant.', null, new \DateTimeImmutable('2026-12-01 09:00'));

        $this->expectException(DataRequestException::class);
        $this->expectExceptionMessageIsOrContains('The member is already excluded.');

        $request->exclude($member, 'Again', null, new \DateTimeImmutable('2026-12-01 09:00'));
    }

    public function testANewVersionStartsOnlyAfterTheCurrentOneWasSubmitted(): void
    {
        $request = new DataRequest($this->user(100), $this->content(), new \DateTimeImmutable('2026-12-01 09:00'));

        $this->expectException(DataRequestException::class);
        $this->expectExceptionMessageIsOrContains('The current version is still open; change it instead.');

        $request->addVersion($this->content(), null, new \DateTimeImmutable('2026-12-01 09:00'));
    }

    /**
     * A submitted request of applicant 100 and the Board members 1 and 2.
     *
     * @return array{DataRequest, array{User, User}}
     */
    private function submitted(): array
    {
        $request = new DataRequest($this->user(100), $this->content(), new \DateTimeImmutable('2026-11-30 09:00'));
        $request->recordSubmission(new \DateTimeImmutable('2026-11-30 10:00'));

        return [$request, [$this->user(1), $this->user(2)]];
    }

    private function user(int $id): User
    {
        $user = new User();
        new \ReflectionProperty(User::class, 'id')->setValue($user, $id);

        return $user;
    }

    private function content(): DataRequestContent
    {
        return new DataRequestContent(
            title: 'Title',
            summary: 'Summary',
            institution: 'University',
            enrichmentPlanned: false,
            purpose: 'Purpose',
            periodFrom: new \DateTimeImmutable('2024-01-01'),
            periodTo: new \DateTimeImmutable('2024-12-31'),
            population: 'All allocations',
            variables: 'Month',
            granularity: 'Month',
            recipients: 'Team',
            enrichmentDetails: null,
            singleCases: false,
            description: 'Description',
            dataNeeds: 'Data needs',
            responsiblePersons: 'Dr. A',
            conflictsOfInterest: 'none',
            ethics: 'Not needed',
        );
    }
}
