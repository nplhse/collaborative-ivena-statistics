<?php

declare(strict_types=1);

namespace App\Tests\Research\Integration\Application;

use App\Research\Application\DataRequest\DataRequestDraft;
use App\Research\Application\DataRequest\DataRequestQueryService;
use App\Research\Application\DataRequest\DataRequestReleaseService;
use App\Research\Application\DataRequest\DataRequestReviewService;
use App\Research\Application\DataRequest\DataRequestService;
use App\Research\Domain\Entity\DataRequest;
use App\Research\Domain\Enum\DataRequestStatus;
use App\Research\Domain\Enum\QueryKind;
use App\Research\Domain\Enum\ReleaseStatus;
use App\Research\Domain\Enum\VoteChoice;
use App\Research\Infrastructure\AccountRemoval\ResearchAccountRemovalParticipant;
use App\Shared\Application\AccountRemoval\RemovedAccount;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Research part of the account removal (ADR 052, #553): the applicant's open requests are withdrawn, which ends the
 * releases to the applicant; the Board member's vote stays.
 */
#[CoversClass(ResearchAccountRemovalParticipant::class)]
#[ResetDatabase]
final class ResearchAccountRemovalParticipantTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use Factories;

    private User $applicant;

    private User $admin;

    protected function setUp(): void
    {
        self::mockTime('2026-12-01 09:00');
        $this->applicant = UserFactory::new()->asParticipant()->create(['username' => 'alice', 'email' => 'alice@example.test']);
        $this->admin = UserFactory::new()->asAdmin()->create();
    }

    public function testASubmittedRequestIsWithdrawn(): void
    {
        $request = $this->submitted();

        $counts = $this->remove();

        self::assertSame(['withdrawn_requests' => 1], $counts);
        self::assertSame(DataRequestStatus::Withdrawn, $request->getStatus());
    }

    public function testAnActiveReleaseToTheAccountEndsAndTheVoteStays(): void
    {
        $request = $this->submitted();
        $member = UserFactory::new()->asBoardMember()->create();
        $review = self::getContainer()->get(DataRequestReviewService::class);
        $review->openRound($member, $request);
        $review->castVote($member, $request, VoteChoice::Approve, null);
        self::getContainer()->get(DataRequestQueryService::class)->add($this->admin, $request, 'total', 'All allocations.', QueryKind::Aggregated, 'SELECT count(*) AS allocations, array_agg(DISTINCT a.hospital_id) AS _hospital_ids FROM allocation a');
        $release = self::getContainer()->get(DataRequestReleaseService::class)->release($this->admin, $request, false);

        $counts = $this->remove();

        self::assertSame(['withdrawn_requests' => 1], $counts, 'withdrawing the approved request ends its release');
        self::assertSame(DataRequestStatus::Withdrawn, $request->getStatus());
        self::assertSame(ReleaseStatus::Revoked, $release->getStatus());
        self::assertSame(1, (int) self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM data_request_vote'));
    }

    public function testAnAccountWithoutResearchDataChangesNothing(): void
    {
        self::assertSame(['withdrawn_requests' => 0], $this->remove());
    }

    /**
     * @return array<string, int>
     */
    private function remove(): array
    {
        return self::getContainer()->get(ResearchAccountRemovalParticipant::class)
            ->removeForAccount(new RemovedAccount((int) $this->applicant->getId(), 'alice', 'alice@example.test'));
    }

    private function submitted(): DataRequest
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

        $service = self::getContainer()->get(DataRequestService::class);
        $request = $service->createDraft($this->applicant, $draft);
        $service->submit($this->applicant, $request);

        return $request;
    }
}
