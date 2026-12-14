<?php

declare(strict_types=1);

namespace App\Tests\Research\Integration\Application;

use App\Research\Application\DataRequest\DataRequestDraft;
use App\Research\Application\DataRequest\DataRequestRefused;
use App\Research\Application\DataRequest\DataRequestReviewService;
use App\Research\Application\DataRequest\DataRequestService;
use App\Research\Domain\Entity\DataRequest;
use App\Research\Domain\Entity\DataRequestComment;
use App\Research\Domain\Enum\DataRequestStatus;
use App\Research\Domain\Enum\RoundKind;
use App\Research\Domain\Enum\RoundOutcome;
use App\Research\Domain\Enum\Visibility;
use App\Research\Domain\Enum\VoteChoice;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Formal check, voting rounds, exclusions, veto and deadlines of data extract requests through the state machine
 * (ADR 045), with a Board of three members. The vote period is 14 days; unless a test says otherwise, the round opens
 * on 2026-12-01 09:00 and ends on 2026-12-15 09:00. Who may check is in DataRequestAccessTest, the voting rules in
 * RoundEvaluatorTest; here one outcome per transition proves the wiring.
 */
#[ResetDatabase]
final class DataRequestReviewServiceTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use Factories;

    private User $applicant;

    /** @var list<User> */
    private array $board;

    private User $admin;

    /**
     * Steps refused on a request in review.
     *
     * @return iterable<string, array{\Closure(DataRequestReviewService, DataRequest, User, list<User>): void, string}>
     */
    public static function refusedStepsInReview(): iterable
    {
        yield 'a return after the formal check' => [static function (DataRequestReviewService $review, DataRequest $request, User $admin): void {
            $review->returnRequest($admin, $request, 'Too late for a return.');
        }, DataRequestRefused::TRANSITION_BLOCKED];
        yield 'a vote of an administrator' => [static function (DataRequestReviewService $review, DataRequest $request, User $admin): void {
            $review->castVote($admin, $request, VoteChoice::Approve, null);
        }, DataRequestRefused::NOT_ELIGIBLE];
        yield 'a veto without a reason' => [static function (DataRequestReviewService $review, DataRequest $request, User $admin, array $board): void {
            $review->castVote($board[0], $request, VoteChoice::Veto, '');
        }, DataRequestRefused::REASON_REQUIRED];
        yield 'an exclusion of someone who is not a Board member' => [static function (DataRequestReviewService $review, DataRequest $request, User $admin): void {
            $review->declareExclusion($admin, $request, UserFactory::new()->asParticipant()->create(), 'Not a Board member.');
        }, DataRequestRefused::NOT_ALLOWED];
        yield 'a member declaring an exclusion for another member' => [static function (DataRequestReviewService $review, DataRequest $request, User $admin, array $board): void {
            $review->declareExclusion($board[1], $request, $board[2], 'Not mine to declare.');
        }, DataRequestRefused::NOT_ALLOWED];
        yield 'resolving a request that is not stalled' => [static function (DataRequestReviewService $review, DataRequest $request, User $admin): void {
            $review->resolveStall($admin, $request, DataRequestReviewService::RESOLVE_RESTART, null);
        }, DataRequestRefused::NOT_ALLOWED];
    }

    /**
     * @return iterable<string, array{VoteChoice, string, Visibility}>
     */
    public static function voteReasons(): iterable
    {
        yield 'the reason of an approval is internal' => [VoteChoice::Approve, 'Looks sound.', Visibility::Internal];
        yield 'the reason of a revision is private, so the applicant reads what to change' => [VoteChoice::Revision, 'Coarser age groups.', Visibility::Private];
    }

    #[\Override]
    protected function setUp(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-12-01 09:00:00'));
        $this->applicant = UserFactory::new()->asParticipant()->create();
        $this->board = [
            UserFactory::new()->asBoardMember()->create(),
            UserFactory::new()->asBoardMember()->create(),
            UserFactory::new()->asBoardMember()->create(),
        ];
        $this->admin = UserFactory::new()->asAdmin()->create();
    }

    public function testTheFormalCheckOpensTheFirstRoundForFourteenDays(): void
    {
        $request = $this->submitted();

        $round = $this->review()->openRound($this->board[0], $request);

        self::assertSame(DataRequestStatus::InReview, $request->getStatus());
        self::assertSame(RoundKind::Initial, $round->getKind());
        self::assertEquals(new \DateTimeImmutable('2026-12-15 09:00:00'), $round->getDeadline());
    }

    public function testABoardMemberWhoAppliesIsNotEligibleInTheirOwnRequest(): void
    {
        $boardApplicant = UserFactory::new()->asBoardMember()->create();
        $request = $this->submitted($boardApplicant);

        $round = $this->review()->openRound($this->board[0], $request);

        self::assertSame(3, $round->getEligibleCount());
        self::assertFalse($round->isEligible($boardApplicant));
    }

    public function testTheApplicantDoesNotOpenTheRound(): void
    {
        $request = $this->submitted();

        $this->expectExceptionObject(new DataRequestRefused(DataRequestRefused::NOT_ALLOWED));

        $this->review()->openRound($this->applicant, $request);
    }

    public function testNoRoundOpensWithoutEligibleMembers(): void
    {
        $this->board[0]->setRoles(['ROLE_USER']);
        $this->board[1]->setRoles(['ROLE_USER']);
        $this->board[2]->setRoles(['ROLE_USER']);
        self::getContainer()->get('doctrine')->getManager()->flush();
        $request = $this->submitted();

        $this->expectExceptionObject(new DataRequestRefused(DataRequestRefused::NO_ELIGIBLE_MEMBERS));

        $this->review()->openRound($this->admin, $request);
    }

    public function testAReturnNeedsAMessage(): void
    {
        $request = $this->submitted();

        $this->expectExceptionObject(new DataRequestRefused(DataRequestRefused::REASON_REQUIRED));

        $this->review()->returnRequest($this->admin, $request, ' ');
    }

    public function testTheFormalCheckReturnsTheRequestWithAMessage(): void
    {
        $request = $this->submitted();

        $this->review()->returnRequest($this->admin, $request, 'Please name the variables.');

        self::assertSame(DataRequestStatus::Returned, $request->getStatus());
        self::assertSame('Please name the variables.', $request->getHandbackMessage());
    }

    public function testTheNextVersionOfAReturnedRequestGoesToTheFormalCheckAgain(): void
    {
        $request = $this->submitted();
        $this->review()->returnRequest($this->admin, $request, 'Please name the variables.');
        $this->applicantService()->updateDraft($this->applicant, $request, $this->draft('Second version'));

        $this->applicantService()->submit($this->applicant, $request);

        self::assertSame(DataRequestStatus::Submitted, $request->getStatus());
        self::assertNull($request->getHandbackMessage());
        self::assertSame([], $request->getRounds());
    }

    public function testAMemberChangesTheirVoteWhileTheRoundIsOpen(): void
    {
        $request = $this->inReview();
        $this->review()->castVote($this->board[0], $request, VoteChoice::Reject, null);

        $this->review()->castVote($this->board[0], $request, VoteChoice::Approve, null);

        self::assertSame(VoteChoice::Approve, $request->getOpenRound()?->voteOf($this->board[0])?->getChoice());
    }

    public function testTheRoundEndsOnceEveryoneVotedAndApprovesTheVersion(): void
    {
        $request = $this->inReview();
        $this->review()->castVote($this->board[0], $request, VoteChoice::Approve, null);
        $this->review()->castVote($this->board[1], $request, VoteChoice::Approve, null);
        self::mockTime(new \DateTimeImmutable('2026-12-02 10:00:00'));

        $this->review()->castVote($this->board[2], $request, VoteChoice::Approve, null);

        self::assertSame(DataRequestStatus::Approved, $request->getStatus());
        self::assertSame(RoundOutcome::Approved, $request->getLastRound()?->getOutcome());
        self::assertSame($request->getCurrentVersion(), $request->getApprovedVersion());
        self::assertEquals(new \DateTimeImmutable('2026-12-02 10:00:00'), $request->getClosedAt());
    }

    /**
     * @param \Closure(DataRequestReviewService, DataRequest, User, list<User>): void $step
     */
    #[DataProvider('refusedStepsInReview')]
    public function testTheServiceRefusesStepsThatDoNotFitARequestInReview(\Closure $step, string $reason): void
    {
        $request = $this->inReview();

        $this->expectExceptionObject(new DataRequestRefused($reason));

        $step($this->review(), $request, $this->admin, $this->board);
    }

    public function testNoExclusionOnceTheRequestIsDecided(): void
    {
        $request = $this->approved();

        $this->expectExceptionObject(new DataRequestRefused(DataRequestRefused::NOT_ALLOWED));

        $this->review()->declareExclusion($this->board[0], $request, $this->board[0], 'Too late.');
    }

    #[DataProvider('voteReasons')]
    public function testAVoteReasonIsACommentOnTheVote(VoteChoice $choice, string $reason, Visibility $visibility): void
    {
        $request = $this->inReview();

        $this->review()->castVote($this->board[0], $request, $choice, $reason);

        $comment = $this->onlyComment($request);
        self::assertSame($reason, $comment->getBody());
        self::assertSame($visibility, $comment->getVisibility());
        self::assertSame($this->board[0], $comment->getAuthor());
        self::assertSame($choice, $comment->getVote()?->getChoice());
    }

    public function testAVoteWithoutAReasonAddsNoComment(): void
    {
        $request = $this->inReview();

        $this->review()->castVote($this->board[0], $request, VoteChoice::Approve, null);

        self::assertSame([], $request->getTopLevelComments());
    }

    public function testAVetoStallsTheRequest(): void
    {
        $request = $this->inReview();

        $this->review()->castVote($this->board[0], $request, VoteChoice::Veto, 'The ethics vote is missing.');

        self::assertSame(DataRequestStatus::Stalled, $request->getStatus());
        self::assertSame(RoundOutcome::Vetoed, $request->getLastRound()?->getOutcome());
    }

    public function testOnlyAnAdministratorResolvesAVeto(): void
    {
        $request = $this->vetoed();

        $this->expectExceptionObject(new DataRequestRefused(DataRequestRefused::NOT_ALLOWED));

        $this->review()->resolveStall($this->board[1], $request, DataRequestReviewService::RESOLVE_RESTART, null);
    }

    public function testAnUnknownResolutionIsRefused(): void
    {
        $request = $this->vetoed();

        $this->expectExceptionObject(new DataRequestRefused(DataRequestRefused::NOT_ALLOWED));

        $this->review()->resolveStall($this->admin, $request, 'archive', null);
    }

    public function testARestartOpensANewRoundWithoutVotes(): void
    {
        $request = $this->vetoed();
        self::mockTime(new \DateTimeImmutable('2026-12-03 09:00:00'));

        $this->review()->resolveStall($this->admin, $request, DataRequestReviewService::RESOLVE_RESTART, null);

        $round = $request->getOpenRound();
        self::assertSame(DataRequestStatus::InReview, $request->getStatus());
        self::assertSame(2, $round?->getNumber());
        self::assertSame(RoundKind::Restart, $round->getKind());
        self::assertSame([], $round->getVotes());
        self::assertEquals(new \DateTimeImmutable('2026-12-17 09:00:00'), $round->getDeadline());
    }

    public function testAnAdministratorClosesAVetoedRequest(): void
    {
        $request = $this->vetoed();

        $this->review()->resolveStall($this->admin, $request, DataRequestReviewService::RESOLVE_CLOSE, 'The Board will not deal with it.');

        self::assertSame(DataRequestStatus::Rejected, $request->getStatus());
    }

    public function testSendingAVetoedRequestBackNeedsAMessage(): void
    {
        $request = $this->vetoed();

        $this->expectExceptionObject(new DataRequestRefused(DataRequestRefused::REASON_REQUIRED));

        $this->review()->resolveStall($this->admin, $request, DataRequestReviewService::RESOLVE_REVISION, '');
    }

    public function testAnAdministratorAsksForARevisionOfAVetoedRequest(): void
    {
        $request = $this->vetoed();

        $this->review()->resolveStall($this->admin, $request, DataRequestReviewService::RESOLVE_REVISION, 'Please name the recipients.');

        self::assertSame(DataRequestStatus::RevisionRequested, $request->getStatus());
        self::assertEquals(new \DateTimeImmutable('2026-12-15 09:00:00'), $request->getRevisionDeadline());
    }

    public function testTheBoardAsksForARevisionForFourteenDays(): void
    {
        $request = $this->inReview();
        $this->review()->castVote($this->board[0], $request, VoteChoice::Revision, null);
        $this->review()->castVote($this->board[1], $request, VoteChoice::Revision, null);

        $this->review()->castVote($this->board[2], $request, VoteChoice::Revision, null);

        self::assertSame(DataRequestStatus::RevisionRequested, $request->getStatus());
        self::assertEquals(new \DateTimeImmutable('2026-12-15 09:00:00'), $request->getRevisionDeadline());
    }

    public function testTheRevisedVersionOpensARoundWithTheApprovalsCarriedOver(): void
    {
        $request = $this->revisionRequested();
        self::mockTime(new \DateTimeImmutable('2026-12-10 09:00:00'));
        $this->applicantService()->updateDraft($this->applicant, $request, $this->draft('With age groups'));

        $this->applicantService()->submit($this->applicant, $request);

        $round = $request->getOpenRound();
        self::assertSame(DataRequestStatus::InReview, $request->getStatus());
        self::assertSame(RoundKind::AfterRevision, $round?->getKind());
        self::assertSame(2, $round->getVersion()->getNumber());
        self::assertEquals(new \DateTimeImmutable('2026-12-24 09:00:00'), $round->getDeadline());
        self::assertCount(1, $round->getVotes(), 'only the approval carries over');
        self::assertTrue($round->voteOf($this->board[0])?->isCarriedOver());
    }

    public function testADueRoundWithTooFewVotesMissesTheQuorum(): void
    {
        $request = $this->inReview();
        $this->review()->castVote($this->board[0], $request, VoteChoice::Approve, null);
        self::mockTime(new \DateTimeImmutable('2026-12-15 09:00:00'));

        $this->review()->closeDueRound($request);

        self::assertSame(DataRequestStatus::Rejected, $request->getStatus());
        self::assertSame(RoundOutcome::QuorumMissed, $request->getLastRound()?->getOutcome());
    }

    public function testARoundBeforeItsDeadlineIsNotClosed(): void
    {
        $request = $this->inReview();
        self::mockTime(new \DateTimeImmutable('2026-12-15 08:59:00'));

        $closed = $this->review()->closeDueRound($request);

        self::assertFalse($closed);
        self::assertSame(DataRequestStatus::InReview, $request->getStatus());
    }

    public function testARevisionThatIsNotSubmittedInTimeExpires(): void
    {
        $request = $this->revisionRequested();
        self::mockTime(new \DateTimeImmutable('2026-12-15 09:00:00'));

        $expired = $this->review()->expireRevision($request);

        self::assertTrue($expired);
        self::assertSame(DataRequestStatus::Expired, $request->getStatus());
        self::assertEquals(new \DateTimeImmutable('2026-12-15 09:00:00'), $request->getClosedAt());
    }

    public function testARequestWithoutARevisionDoesNotExpire(): void
    {
        $request = $this->inReview();

        $expired = $this->review()->expireRevision($request);

        self::assertFalse($expired);
    }

    public function testAnExcludedMemberLeavesTheRoundWithTheirVote(): void
    {
        $request = $this->inReview();
        $this->review()->castVote($this->board[0], $request, VoteChoice::Reject, null);
        $this->review()->castVote($this->board[1], $request, VoteChoice::Approve, null);

        $this->review()->declareExclusion($this->board[0], $request, $this->board[0], 'I advise the applicant.');

        $round = $request->getLastRound();
        self::assertTrue($request->isExcluded($this->board[0]));
        self::assertSame(2, $round?->getEligibleCount());
        self::assertNull($round->voteOf($this->board[0]));
        self::assertSame(DataRequestStatus::InReview, $request->getStatus(), 'one of the two members left has voted');
    }

    public function testAnExcludedMemberDoesNotVote(): void
    {
        $request = $this->inReview();
        $this->review()->declareExclusion($this->board[0], $request, $this->board[0], 'I advise the applicant.');

        $this->expectExceptionObject(new DataRequestRefused(DataRequestRefused::NOT_ELIGIBLE));

        $this->review()->castVote($this->board[0], $request, VoteChoice::Approve, null);
    }

    public function testAMemberIsExcludedOnlyOnce(): void
    {
        $request = $this->inReview();
        $this->review()->declareExclusion($this->admin, $request, $this->board[0], 'Advises the applicant.');

        $this->expectExceptionObject(new DataRequestRefused(DataRequestRefused::ALREADY_EXCLUDED));

        $this->review()->declareExclusion($this->admin, $request, $this->board[0], 'Again.');
    }

    public function testAnExclusionThatLeavesOnlyApprovalsCompletesTheRound(): void
    {
        $request = $this->inReview();
        $this->review()->castVote($this->board[1], $request, VoteChoice::Approve, null);
        $this->review()->declareExclusion($this->board[0], $request, $this->board[0], 'I advise the applicant.');

        $this->review()->declareExclusion($this->admin, $request, $this->board[2], 'Same department as the applicant.');

        self::assertSame(DataRequestStatus::Approved, $request->getStatus());
    }

    public function testAWithdrawalCancelsTheOpenRound(): void
    {
        $request = $this->inReview();

        $this->applicantService()->withdraw($this->applicant, $request);

        self::assertSame(DataRequestStatus::Withdrawn, $request->getStatus());
        self::assertSame(RoundOutcome::Cancelled, $request->getLastRound()?->getOutcome());
    }

    public function testNoVoteAfterTheWithdrawal(): void
    {
        $request = $this->inReview();
        $this->applicantService()->withdraw($this->applicant, $request);

        $this->expectExceptionObject(new DataRequestRefused(DataRequestRefused::NO_OPEN_ROUND));

        $this->review()->castVote($this->board[0], $request, VoteChoice::Approve, null);
    }

    private function onlyComment(DataRequest $request): DataRequestComment
    {
        $comments = $request->getTopLevelComments();
        self::assertCount(1, $comments);

        return $comments[0];
    }

    private function submitted(?User $applicant = null): DataRequest
    {
        $applicant ??= $this->applicant;
        $request = $this->applicantService()->createDraft($applicant, $this->draft('Stroke pathways'));
        $this->applicantService()->submit($applicant, $request);

        return $request;
    }

    private function inReview(): DataRequest
    {
        $request = $this->submitted();
        $this->review()->openRound($this->board[0], $request);

        return $request;
    }

    private function approved(): DataRequest
    {
        $request = $this->inReview();
        $this->review()->castVote($this->board[0], $request, VoteChoice::Approve, null);
        $this->review()->castVote($this->board[1], $request, VoteChoice::Approve, null);
        $this->review()->castVote($this->board[2], $request, VoteChoice::Approve, null);

        return $request;
    }

    private function vetoed(): DataRequest
    {
        $request = $this->inReview();
        $this->review()->castVote($this->board[0], $request, VoteChoice::Veto, 'Out of scope.');

        return $request;
    }

    /** Member 1 approved, members 2 and 3 asked for a revision; the revision is due on 2026-12-15 09:00. */
    private function revisionRequested(): DataRequest
    {
        $request = $this->inReview();
        $this->review()->castVote($this->board[0], $request, VoteChoice::Approve, null);
        $this->review()->castVote($this->board[1], $request, VoteChoice::Revision, null);
        $this->review()->castVote($this->board[2], $request, VoteChoice::Revision, null);

        return $request;
    }

    private function draft(string $title): DataRequestDraft
    {
        $draft = new DataRequestDraft();
        $draft->title = $title;
        $draft->summary = 'Summary';
        $draft->institution = 'University';
        $draft->purpose = 'Purpose';
        $draft->periodFrom = new \DateTimeImmutable('2024-01-01');
        $draft->periodTo = new \DateTimeImmutable('2024-12-31');
        $draft->population = 'All allocations';
        $draft->variables = 'Month';
        $draft->granularity = 'Month';
        $draft->recipients = 'Team';
        $draft->description = 'Description';
        $draft->dataNeeds = 'Data needs';
        $draft->responsiblePersons = 'Dr. A';
        $draft->conflictsOfInterest = 'none';
        $draft->ethics = 'Not needed';

        return $draft;
    }

    private function review(): DataRequestReviewService
    {
        return self::getContainer()->get(DataRequestReviewService::class);
    }

    private function applicantService(): DataRequestService
    {
        return self::getContainer()->get(DataRequestService::class);
    }
}
