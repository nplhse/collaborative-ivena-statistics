<?php

declare(strict_types=1);

namespace App\Tests\Research\Integration\Scheduler;

use App\Research\Application\DataRequest\DataRequestDraft;
use App\Research\Application\DataRequest\DataRequestReviewService;
use App\Research\Application\DataRequest\DataRequestService;
use App\Research\Application\Message\EvaluateDataRequestDeadlinesMessage;
use App\Research\Domain\Entity\DataRequest;
use App\Research\Domain\Enum\DataRequestStatus;
use App\Research\Domain\Enum\VoteChoice;
use App\Research\Infrastructure\Notification\DataRequestReminders;
use App\Research\Infrastructure\Repository\DataRequestRepository;
use App\Research\Infrastructure\Scheduler\EvaluateDataRequestDeadlinesMessageHandler;
use App\Shared\Application\JobRun\CurrentJobRunInterface;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * The scheduler job `research_data_request_deadlines` (ADR 045) finds what is due, hands it to the review service and
 * records what it did in the job run. Which requests are due is in DataRequestRepositoryTest, what a due round or
 * revision becomes in DataRequestReviewServiceTest.
 *
 * The Board has two members; the round opens on 2026-12-01 09:00 and ends on 2026-12-15 09:00.
 */
#[CoversClass(EvaluateDataRequestDeadlinesMessageHandler::class)]
#[ResetDatabase]
final class EvaluateDataRequestDeadlinesMessageHandlerTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use Factories;

    /** @var array<string, int|bool|string|null> */
    private array $metrics = [];

    private ?string $skipped = null;

    /** @var list<User> */
    private array $board;

    #[\Override]
    protected function setUp(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-12-01 09:00:00'));
        $this->board = [UserFactory::new()->asBoardMember()->create(), UserFactory::new()->asBoardMember()->create()];
    }

    public function testADueRoundIsClosed(): void
    {
        $request = $this->inReview();
        self::mockTime(new \DateTimeImmutable('2026-12-15 09:00:00'));

        $this->handler()(new EvaluateDataRequestDeadlinesMessage());

        self::assertSame(DataRequestStatus::Rejected, $request->getStatus(), 'nobody voted');
        self::assertSame(['rounds_closed' => 1, 'revisions_expired' => 0, 'skipped' => 0, 'reminders_due' => 0], $this->metrics);
    }

    public function testADueRevisionExpires(): void
    {
        $request = $this->inReview();
        $this->review()->castVote($this->board[0], $request, VoteChoice::Revision, null);
        $this->review()->castVote($this->board[1], $request, VoteChoice::Revision, null);
        self::mockTime(new \DateTimeImmutable('2026-12-15 09:00:00'));

        $this->handler()(new EvaluateDataRequestDeadlinesMessage());

        self::assertSame(DataRequestStatus::Expired, $request->getStatus());
        self::assertSame(['rounds_closed' => 0, 'revisions_expired' => 1, 'skipped' => 0, 'reminders_due' => 0], $this->metrics);
    }

    public function testRemindersBeforeTheDeadlineAreCounted(): void
    {
        $this->inReview();
        self::mockTime(new \DateTimeImmutable('2026-12-13 10:00:00'));

        $this->handler()(new EvaluateDataRequestDeadlinesMessage());

        self::assertSame(['rounds_closed' => 0, 'revisions_expired' => 0, 'skipped' => 0, 'reminders_due' => 2], $this->metrics);
    }

    public function testARunWithNothingDueIsSkipped(): void
    {
        $this->inReview();

        $this->handler()(new EvaluateDataRequestDeadlinesMessage());

        self::assertSame('nothing_due', $this->skipped);
        self::assertSame([], $this->metrics);
    }

    private function handler(): EvaluateDataRequestDeadlinesMessageHandler
    {
        $jobRun = $this->createStub(CurrentJobRunInterface::class);
        $jobRun->method('addMetrics')->willReturnCallback(function (array $metrics): void {
            $this->metrics = [...$this->metrics, ...$metrics];
        });
        $jobRun->method('markSkipped')->willReturnCallback(function (string $reason): void {
            $this->skipped = $reason;
        });
        $container = self::getContainer();

        return new EvaluateDataRequestDeadlinesMessageHandler(
            $container->get(DataRequestRepository::class),
            $this->review(),
            $container->get(ClockInterface::class),
            $jobRun,
            $container->get(DataRequestReminders::class),
        );
    }

    private function inReview(): DataRequest
    {
        $applicant = UserFactory::new()->asParticipant()->create();
        $service = self::getContainer()->get(DataRequestService::class);
        $request = $service->createDraft($applicant, $this->draft());
        $service->submit($applicant, $request);
        $this->review()->openRound($this->board[0], $request);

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
}
