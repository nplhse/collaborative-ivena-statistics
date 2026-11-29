<?php

declare(strict_types=1);

namespace App\Tests\Research\Integration\Application;

use App\Research\Application\DataRequest\DataRequestCommentService;
use App\Research\Application\DataRequest\DataRequestDraft;
use App\Research\Application\DataRequest\DataRequestRefused;
use App\Research\Application\DataRequest\DataRequestReviewService;
use App\Research\Application\DataRequest\DataRequestService;
use App\Research\Application\DataRequest\DataRequestTimeline;
use App\Research\Application\DataRequest\TimelineEntry;
use App\Research\Domain\Entity\DataRequest;
use App\Research\Domain\Entity\DataRequestComment;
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
 * Posting on the timeline of a data extract request (ADR 045): the level checks of DataRequestAccess applied to a post,
 * replies narrowed to their comment, and the timeline of real recorded events per reader. Who reads and writes which
 * level is in DataRequestAccessTest.
 */
#[ResetDatabase]
final class DataRequestCommentServiceTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use Factories;

    /**
     * Posts of the applicant that are refused.
     *
     * @return iterable<string, array{string, Visibility, ?int, string}>
     */
    public static function refusedPosts(): iterable
    {
        yield 'a level the applicant does not write' => ['Board only?', Visibility::Internal, null, DataRequestRefused::NOT_ALLOWED];
        yield 'an empty comment' => ['   ', Visibility::Public, null, DataRequestRefused::COMMENT_INVALID];
        yield 'a comment over 5000 characters' => [str_repeat('x', 5001), Visibility::Public, null, DataRequestRefused::COMMENT_INVALID];
        yield 'a reply to an unknown comment' => ['Reply', Visibility::Public, 999999, DataRequestRefused::NOT_ALLOWED];
    }

    /**
     * The timeline after a submission, an opened round, a public comment of the applicant and a vote for a revision
     * with its reason.
     *
     * @return iterable<string, array{list<Visibility>, list<string>}>
     */
    public static function timelines(): iterable
    {
        yield 'the Board reads every entry' => [[Visibility::Internal, Visibility::Private, Visibility::Public], ['submitted', 'round_opened', 'comment', 'voted', 'comment', 'round_closed']];
        yield 'the applicant reads the reason for the revision, not the vote' => [[Visibility::Private, Visibility::Public], ['submitted', 'round_opened', 'comment', 'comment', 'round_closed']];
        yield 'everyone else reads the public entries' => [[Visibility::Public], ['submitted', 'round_opened', 'comment', 'round_closed']];
    }

    public function testACommentIsPostedOnTheCurrentVersion(): void
    {
        $applicant = UserFactory::new()->asParticipant()->create();
        $request = $this->submitted($applicant);

        $this->comments()->post($applicant, $request, 'Happy to answer questions.', Visibility::Public, null);

        $comment = $this->only($request);
        self::assertSame('Happy to answer questions.', $comment->getBody());
        self::assertSame($applicant, $comment->getAuthor());
        self::assertSame(Visibility::Public, $comment->getVisibility());
        self::assertSame(1, $comment->getVersion()->getNumber());
    }

    #[DataProvider('refusedPosts')]
    public function testThePostIsRefused(string $body, Visibility $visibility, ?int $parentId, string $reason): void
    {
        $applicant = UserFactory::new()->asParticipant()->create();
        $request = $this->submitted($applicant);

        $this->expectExceptionObject(new DataRequestRefused($reason));

        $this->comments()->post($applicant, $request, $body, $visibility, $parentId);
    }

    public function testAReplyToAnInternalCommentStaysInternal(): void
    {
        $request = $this->submitted(UserFactory::new()->asParticipant()->create());
        $this->comments()->post(UserFactory::new()->asBoardMember()->create(), $request, 'Board only: the period seems long.', Visibility::Internal, null);
        $internal = $this->only($request);

        // The form sent "public".
        $this->comments()->post(UserFactory::new()->asBoardMember()->create(), $request, 'Agreed.', Visibility::Public, $internal->getId());

        self::assertSame(Visibility::Internal, $internal->getChildren()[0]->getVisibility());
    }

    public function testTheApplicantDoesNotReplyToACommentTheyCannotRead(): void
    {
        $applicant = UserFactory::new()->asParticipant()->create();
        $request = $this->submitted($applicant);
        $this->comments()->post(UserFactory::new()->asBoardMember()->create(), $request, 'Board only: the period seems long.', Visibility::Internal, null);

        $this->expectExceptionObject(new DataRequestRefused(DataRequestRefused::NOT_ALLOWED));

        $this->comments()->post($applicant, $request, 'Can I see this?', Visibility::Private, $this->only($request)->getId());
    }

    public function testABoardMemberRepliesInternallyToAPrivateComment(): void
    {
        $applicant = UserFactory::new()->asParticipant()->create();
        $member = UserFactory::new()->asBoardMember()->create();
        $request = $this->submitted($applicant);
        $this->comments()->post($member, $request, 'Which hospitals exactly?', Visibility::Private, null);
        $private = $this->only($request);

        $this->comments()->post($member, $request, 'Board note on it.', Visibility::Internal, $private->getId());

        self::assertSame(Visibility::Internal, $private->getChildren()[0]->getVisibility());
    }

    /**
     * @param list<Visibility> $readable
     * @param list<string>     $expected
     */
    #[DataProvider('timelines')]
    public function testTheTimelineMixesEventsAndCommentsForTheReader(array $readable, array $expected): void
    {
        $applicant = UserFactory::new()->asParticipant()->create();
        $member = UserFactory::new()->asBoardMember()->create();
        self::mockTime(new \DateTimeImmutable('2026-12-01 09:00:00'));
        $request = $this->submitted($applicant);
        self::mockTime(new \DateTimeImmutable('2026-12-01 10:00:00'));
        $this->review()->openRound($member, $request);
        self::mockTime(new \DateTimeImmutable('2026-12-01 11:00:00'));
        $this->comments()->post($applicant, $request, 'Happy to answer questions.', Visibility::Public, null);
        self::mockTime(new \DateTimeImmutable('2026-12-01 12:00:00'));
        $this->review()->castVote($member, $request, VoteChoice::Revision, 'Please add age groups.');

        $timeline = DataRequestTimeline::build($request, $readable);

        self::assertSame($expected, $this->kinds($timeline));
    }

    /**
     * @param list<TimelineEntry> $entries
     *
     * @return list<string>
     */
    private function kinds(array $entries): array
    {
        return array_map(static fn (TimelineEntry $entry): string => $entry->event?->getType()->value ?? 'comment', $entries);
    }

    private function only(DataRequest $request): DataRequestComment
    {
        $comments = $request->getTopLevelComments();
        self::assertCount(1, $comments);

        return $comments[0];
    }

    private function submitted(User $applicant): DataRequest
    {
        $request = $this->service()->createDraft($applicant, $this->draft());
        $this->service()->submit($applicant, $request);

        return $request;
    }

    private function draft(): DataRequestDraft
    {
        $draft = new DataRequestDraft();
        $draft->title = 'Stroke pathways';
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

    private function service(): DataRequestService
    {
        return self::getContainer()->get(DataRequestService::class);
    }

    private function review(): DataRequestReviewService
    {
        return self::getContainer()->get(DataRequestReviewService::class);
    }

    private function comments(): DataRequestCommentService
    {
        return self::getContainer()->get(DataRequestCommentService::class);
    }
}
