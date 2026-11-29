<?php

declare(strict_types=1);

namespace App\Tests\Research\Integration\Notification;

use App\Research\Application\DataRequest\DataRequestCommentService;
use App\Research\Application\DataRequest\DataRequestDraft;
use App\Research\Application\DataRequest\DataRequestReviewService;
use App\Research\Application\DataRequest\DataRequestService;
use App\Research\Domain\Entity\DataRequest;
use App\Research\Domain\Enum\Visibility;
use App\Research\Domain\Enum\VoteChoice;
use App\Research\Infrastructure\Notification\DataRequestReminders;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Who hears what about a data extract request (ADR 045): the Board of rounds, vetoes, comments and withdrawals, the
 * applicant of decisions and comments, administrators of approvals and vetoes, each once. The Board has two members;
 * unless a test says otherwise, the round opens on 2026-12-01 09:00 and ends on 2026-12-15 09:00.
 */
#[ResetDatabase]
final class DataRequestNotificationTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use Factories;

    private User $applicant;

    /** @var list<User> */
    private array $board;

    private User $admin;

    #[\Override]
    protected function setUp(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-12-01 09:00:00'));
        $this->applicant = UserFactory::new()->asParticipant()->create();
        $this->board = [
            UserFactory::new()->asBoardMember()->create(),
            UserFactory::new()->asBoardMember()->create(),
        ];
        $this->admin = UserFactory::new()->asAdmin()->create();
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function reminderWindow(): iterable
    {
        yield 'more than 48 hours before the deadline' => ['2026-12-13 08:59:00', 0];
        yield '48 hours before the deadline' => ['2026-12-13 09:00:00', 1];
    }

    public function testASubmissionIsNotNotifiedByDefault(): void
    {
        $this->submitted();

        self::assertSame([], $this->types($this->board[0]));
    }

    public function testTheBoardHearsOfAnOpenedRound(): void
    {
        $request = $this->submitted();

        $this->review()->openRound($this->admin, $request);

        self::assertSame(['research.board_vote:opened'], $this->types($this->board[0]));
        self::assertSame(['research.board_vote:opened'], $this->types($this->board[1]));
        self::assertSame(['number' => (int) $request->getId(), 'title' => 'Stroke pathways', 'kind' => 'opened', 'round' => 1, 'version' => 1], $this->parameters($this->board[0], 'research.board_vote'));
        self::assertSame('ROLE_BOARD_MEMBER', $this->requiredRole('research.board_vote'), 'only Board members see Board types');
    }

    public function testTheApplicantAndAdministratorsHearOfTheApproval(): void
    {
        $request = $this->inReview();
        $this->review()->castVote($this->board[0], $request, VoteChoice::Approve, null);

        $this->review()->castVote($this->board[1], $request, VoteChoice::Approve, null);

        self::assertSame(['research.decided'], $this->types($this->applicant));
        self::assertSame('approved', $this->parameters($this->applicant, 'research.decided')['outcome']);
        self::assertSame('app_data_requests_show', $this->row($this->applicant, 'research.decided')['action_route']);
        self::assertNull($this->requiredRole('research.decided'), 'decisions reach any applicant');
        self::assertSame(['research.admin:approved'], $this->types($this->admin));
        self::assertSame('ROLE_ADMIN', $this->requiredRole('research.admin'));
    }

    public function testACommentReachesTheApplicantAndTheMembersWhoTookPartButNotItsAuthor(): void
    {
        $request = $this->inReview();
        $this->review()->castVote($this->board[0], $request, VoteChoice::Approve, null);
        $outsider = UserFactory::new()->asBoardMember()->create();

        $this->comments()->post($this->board[1], $request, 'Which hospitals?', Visibility::Private, null);

        self::assertSame(['research.commented:own'], $this->types($this->applicant));
        self::assertContains('research.commented:took_part', $this->types($this->board[0]), 'the member voted');
        self::assertNotContains('research.commented:took_part', $this->types($this->board[1]));
        self::assertSame([], $this->types($outsider), 'did not take part');
    }

    public function testAnInternalCommentStaysWithTheBoard(): void
    {
        $request = $this->inReview();
        $this->comments()->post($this->board[1], $request, 'Which hospitals?', Visibility::Private, null);

        $this->comments()->post($this->board[0], $request, 'Board only.', Visibility::Internal, null);

        self::assertCount(1, $this->rows($this->applicant, 'research.commented'));
        self::assertCount(1, $this->rows($this->board[1], 'research.commented'), 'the author of the first comment took part');
    }

    public function testTheApplicantDoesNotHearOfTheirOwnComment(): void
    {
        $request = $this->inReview();

        $this->comments()->post($this->applicant, $request, 'All participating ones.', Visibility::Private, null);

        self::assertSame([], $this->rows($this->applicant, 'research.commented'));
    }

    public function testAVetoReachesTheApplicantTheOtherMembersAndAdministrators(): void
    {
        $request = $this->inReview();

        $this->review()->castVote($this->board[0], $request, VoteChoice::Veto, 'Too detailed.');

        self::assertSame('stalled', $this->parameters($this->applicant, 'research.decided')['outcome']);
        self::assertContains('research.board_status:vetoed', $this->types($this->board[1]));
        self::assertNotContains('research.board_status:vetoed', $this->types($this->board[0]), 'not the member who vetoed');
        self::assertContains('research.admin:vetoed', $this->types($this->admin));
    }

    public function testAWithdrawalReachesTheBoard(): void
    {
        $request = $this->inReview();

        self::getContainer()->get(DataRequestService::class)->withdraw($this->applicant, $request);

        self::assertContains('research.board_status:withdrawn', $this->types($this->board[0]));
        self::assertNotContains('research.board_status:withdrawn', $this->types($this->applicant));
    }

    public function testARequestedRevisionReachesTheApplicant(): void
    {
        $request = $this->inReview();
        $this->review()->castVote($this->board[0], $request, VoteChoice::Approve, null);

        $this->review()->castVote($this->board[1], $request, VoteChoice::Revision, 'Coarser age groups.');

        self::assertSame(['revision_requested'], $this->outcomes());
    }

    public function testARevisedVersionReachesTheMembersWhoseApprovalWasCarriedOver(): void
    {
        $request = $this->inReview();
        $this->review()->castVote($this->board[0], $request, VoteChoice::Approve, null);
        $this->review()->castVote($this->board[1], $request, VoteChoice::Revision, 'Coarser age groups.');
        $service = self::getContainer()->get(DataRequestService::class);
        $service->updateDraft($this->applicant, $request, $this->draft());

        $service->submit($this->applicant, $request);

        // The reason of the revision vote is a comment, which the other member hears of.
        self::assertSame(['research.board_vote:opened', 'research.commented:took_part', 'research.board_vote:revision'], $this->types($this->board[0]));
        self::assertSame(['research.board_vote:opened', 'research.board_vote:opened'], $this->types($this->board[1]));
    }

    public function testAReturnReachesTheApplicant(): void
    {
        $request = $this->submitted();

        $this->review()->returnRequest($this->admin, $request, 'Please name the age groups.');

        self::assertSame(['returned'], $this->outcomes());
    }

    public function testClosingAVetoedRequestReachesTheApplicant(): void
    {
        $request = $this->inReview();
        $this->review()->castVote($this->board[0], $request, VoteChoice::Veto, 'No.');

        $this->review()->resolveStall($this->admin, $request, 'close', null);

        self::assertSame(['stalled', 'rejected'], $this->outcomes());
    }

    public function testAnExpiredRevisionReachesTheApplicant(): void
    {
        $request = $this->inReview();
        $this->review()->castVote($this->board[0], $request, VoteChoice::Revision, null);
        $this->review()->castVote($this->board[1], $request, VoteChoice::Revision, null);
        self::mockTime(new \DateTimeImmutable('2026-12-15 09:00:00'));

        $this->review()->expireRevision($request);

        self::assertSame(['revision_requested', 'expired'], $this->outcomes());
    }

    #[DataProvider('reminderWindow')]
    public function testMembersWhoHaveNotVotedAreRemindedWithin48HoursOfTheDeadline(string $at, int $expected): void
    {
        $this->inReview();

        $this->reminders()->send(new \DateTimeImmutable($at));

        self::assertSame($expected, array_count_values($this->types($this->board[1]))['research.board_vote:reminder'] ?? 0);
    }

    public function testAMemberIsRemindedOnce(): void
    {
        $this->inReview();
        $this->reminders()->send(new \DateTimeImmutable('2026-12-13 10:00:00'));

        $this->reminders()->send(new \DateTimeImmutable('2026-12-13 11:00:00'));

        self::assertSame(1, array_count_values($this->types($this->board[1]))['research.board_vote:reminder'] ?? 0);
    }

    public function testAMemberWhoVotedIsNotReminded(): void
    {
        $request = $this->inReview();
        $this->review()->castVote($this->board[0], $request, VoteChoice::Approve, null);

        $this->reminders()->send(new \DateTimeImmutable('2026-12-13 10:00:00'));

        self::assertNotContains('research.board_vote:reminder', $this->types($this->board[0]));
    }

    /** @return list<string> */
    private function outcomes(): array
    {
        return array_map(static fn (array $row): string => (string) json_decode((string) $row['parameters'], true, flags: \JSON_THROW_ON_ERROR)['outcome'], $this->rows($this->applicant, 'research.decided'));
    }

    private function requiredRole(string $type): mixed
    {
        return self::getContainer()->get(Connection::class)->fetchOne('SELECT required_role FROM notification WHERE type = ? LIMIT 1', [$type]);
    }

    /**
     * Type and occasion of each notification, for example "research.board_vote:opened".
     *
     * @return list<string>
     */
    private function types(User $recipient): array
    {
        $rows = self::getContainer()->get(Connection::class)->fetchAllAssociative('SELECT type, parameters FROM notification WHERE recipient_id = ? ORDER BY id', [$recipient->getId()]);

        return array_map(static function (array $row): string {
            /** @var array<string, mixed> $parameters */
            $parameters = json_decode((string) $row['parameters'], true, flags: \JSON_THROW_ON_ERROR);
            $occasion = $parameters['kind'] ?? (isset($parameters['own']) ? ($parameters['own'] ? 'own' : 'took_part') : null);

            return (string) $row['type'].(null === $occasion ? '' : ':'.$occasion);
        }, $rows);
    }

    /** @return list<array<string, mixed>> */
    private function rows(User $recipient, string $type): array
    {
        return self::getContainer()->get(Connection::class)->fetchAllAssociative('SELECT parameters, action_route FROM notification WHERE recipient_id = ? AND type = ? ORDER BY id', [$recipient->getId(), $type]);
    }

    /** @return array<string, mixed> */
    private function row(User $recipient, string $type): array
    {
        $rows = $this->rows($recipient, $type);
        self::assertCount(1, $rows);

        return $rows[0];
    }

    /** @return array<string, mixed> */
    private function parameters(User $recipient, string $type): array
    {
        /** @var array<string, mixed> $parameters */
        $parameters = json_decode((string) $this->row($recipient, $type)['parameters'], true, flags: \JSON_THROW_ON_ERROR);

        return $parameters;
    }

    private function inReview(): DataRequest
    {
        $request = $this->submitted();
        $this->review()->openRound($this->admin, $request);

        return $request;
    }

    private function submitted(): DataRequest
    {
        $service = self::getContainer()->get(DataRequestService::class);
        $request = $service->createDraft($this->applicant, $this->draft());
        $service->submit($this->applicant, $request);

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

    private function review(): DataRequestReviewService
    {
        return self::getContainer()->get(DataRequestReviewService::class);
    }

    private function reminders(): DataRequestReminders
    {
        return self::getContainer()->get(DataRequestReminders::class);
    }

    private function comments(): DataRequestCommentService
    {
        return self::getContainer()->get(DataRequestCommentService::class);
    }
}
