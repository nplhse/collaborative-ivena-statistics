<?php

declare(strict_types=1);

namespace App\Tests\Research\Integration\Repository;

use App\Research\Domain\Entity\DataRequest;
use App\Research\Domain\Entity\DataRequestRelease;
use App\Research\Domain\Enum\QueryKind;
use App\Research\Domain\Enum\RoundKind;
use App\Research\Domain\ValueObject\DataRequestContent;
use App\Research\Infrastructure\Repository\DataRequestRepository;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * The lists of data extract requests and what the scheduler and the cleanup job find due (ADR 045). A deadline is due
 * from the minute it is reached.
 */
#[ResetDatabase]
final class DataRequestRepositoryTest extends KernelTestCase
{
    use Factories;

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function roundDeadline(): iterable
    {
        yield 'one minute before the deadline' => ['2026-12-15 08:59', 0];
        yield 'at the deadline' => ['2026-12-15 09:00', 1];
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function downloadPeriod(): iterable
    {
        yield 'one minute before the seven days end' => ['2026-12-08 08:59', 0];
        yield 'when the seven days end' => ['2026-12-08 09:00', 1];
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function releasePeriod(): iterable
    {
        yield 'one minute before the three months end' => ['2027-03-01 08:59', 0];
        yield 'when the three months end' => ['2027-03-01 09:00', 1];
    }

    public function testTheListShowsSubmittedRequestsAndOnlyTheViewersDrafts(): void
    {
        $viewer = UserFactory::new()->asParticipant()->create();
        $other = UserFactory::new()->asParticipant()->create();
        $this->save($this->draft($other, 'Other draft', '2026-11-20 10:00'));
        $this->save($this->submitted($other, 'Other submitted early', '2026-11-01 10:00', '2026-11-02 10:00'));
        $this->save($this->submitted($other, 'Other submitted late', '2026-11-03 10:00', '2026-11-10 10:00'));
        $this->save($this->draft($viewer, 'Own draft', '2026-11-05 10:00'));

        $requests = $this->repository()->findVisibleTo($viewer);

        // Sorted by first submission, drafts by creation: 10 Nov, 5 Nov, 2 Nov.
        self::assertSame(['Other submitted late', 'Own draft', 'Other submitted early'], $this->titles($requests));
    }

    public function testRequestsOfTheApplicantComeNewestFirst(): void
    {
        $applicant = UserFactory::new()->asParticipant()->create();
        $this->save($this->draft($applicant, 'Older', '2026-11-01 10:00'));
        $this->save($this->submitted($applicant, 'Newer', '2026-11-02 10:00', '2026-11-03 10:00'));
        $this->save($this->submitted(UserFactory::new()->asParticipant()->create(), 'Someone else', '2026-11-04 10:00', '2026-11-04 11:00'));

        $requests = $this->repository()->findForRequester($applicant);

        self::assertSame(['Newer', 'Older'], $this->titles($requests));
    }

    /** The round opened on 2026-12-01 09:00 ends on 2026-12-15 09:00. */
    #[DataProvider('roundDeadline')]
    public function testARoundIsDueAtItsDeadline(string $now, int $expected): void
    {
        $request = $this->submitted(UserFactory::new()->asParticipant()->create(), 'In review', '2026-11-30 09:00', '2026-11-30 10:00');
        $request->setMarking('in_review');
        $request->openRound(RoundKind::Initial, [1], null, new \DateTimeImmutable('2026-12-01 09:00'), new \DateTimeImmutable('2026-12-15 09:00'));
        $this->save($request);

        $due = $this->repository()->findWithRoundDueBy(new \DateTimeImmutable($now));

        self::assertCount($expected, $due);
    }

    public function testAClosedRequestHasNoDueRound(): void
    {
        $request = $this->submitted(UserFactory::new()->asParticipant()->create(), 'Withdrawn', '2026-11-30 09:00', '2026-11-30 10:00');
        $request->setMarking('in_review');
        $request->openRound(RoundKind::Initial, [1], null, new \DateTimeImmutable('2026-12-01 09:00'), new \DateTimeImmutable('2026-12-15 09:00'));
        $request->setMarking('withdrawn');
        $this->save($request);

        $due = $this->repository()->findWithRoundDueBy(new \DateTimeImmutable('2026-12-16 09:00'));

        self::assertSame([], $due);
    }

    #[DataProvider('roundDeadline')]
    public function testARevisionIsDueAtItsDeadline(string $now, int $expected): void
    {
        $request = $this->submitted(UserFactory::new()->asParticipant()->create(), 'Revision', '2026-11-30 09:00', '2026-11-30 10:00');
        $request->setMarking('revision_requested');
        $request->requestRevisionUntil(new \DateTimeImmutable('2026-12-15 09:00'));
        $this->save($request);

        $due = $this->repository()->findWithRevisionDueBy(new \DateTimeImmutable($now));

        self::assertCount($expected, $due);
    }

    /** The archive provided on 2026-12-01 09:00 is downloadable until 2026-12-08 09:00. */
    #[DataProvider('downloadPeriod')]
    public function testAnExportRunExpiresWhenItsDownloadPeriodEnds(string $now, int $expected): void
    {
        $this->save($this->withAvailableRun());

        $expired = $this->repository()->findExportRunsExpiredBy(new \DateTimeImmutable($now));

        self::assertCount($expected, $expired);
    }

    /** The release of 2026-12-01 09:00 is valid until 2027-03-01 09:00. */
    #[DataProvider('releasePeriod')]
    public function testAnUnusedReleaseExpiresWhenItsThreeMonthsEnd(string $now, int $expected): void
    {
        [$request] = $this->released();
        $this->save($request);

        $expired = $this->repository()->findReleasesExpiredBy(new \DateTimeImmutable($now));

        self::assertCount($expected, $expired);
    }

    public function testAUsedReleaseDoesNotExpire(): void
    {
        $this->save($this->withAvailableRun());

        $expired = $this->repository()->findReleasesExpiredBy(new \DateTimeImmutable('2027-03-01 09:00'));

        self::assertSame([], $expired);
    }

    /**
     * @param list<DataRequest> $requests
     *
     * @return list<string>
     */
    private function titles(array $requests): array
    {
        return array_map(static fn (DataRequest $request): string => $request->getCurrentVersion()->getTitle(), $requests);
    }

    /**
     * Release 1 of an approved request with the checked query "q", created on 2026-12-01 09:00 for the applicant.
     *
     * @return array{DataRequest, DataRequestRelease, User}
     */
    private function released(): array
    {
        $applicant = UserFactory::new()->asParticipant()->create();
        $request = $this->submitted($applicant, 'Approved', '2026-11-30 09:00', '2026-11-30 10:00');
        $request->setMarking('approved');
        $request->addQuery('q', 'Description', QueryKind::Aggregated, 'SELECT 1', null, new \DateTimeImmutable('2026-11-30 12:00'))
            ->getCurrentVersion()
            ->recordCheck([], new \DateTimeImmutable('2026-11-30 12:00'));

        return [$request, $request->release(null, false, null, new \DateTimeImmutable('2026-12-01 09:00')), $applicant];
    }

    /** The archive of release 1, provided on 2026-12-01 09:00. */
    private function withAvailableRun(): DataRequest
    {
        [$request, $release, $applicant] = $this->released();
        $run = $release->startExport($applicant, new \DateTimeImmutable('2026-12-01 09:00'), 'de');
        $run->start(new \DateTimeImmutable('2026-12-01 09:00'));
        $run->provide('0123456789abcdef0123456789abcdef.tar.gz', 1, 'x', [], new \DateTimeImmutable('2026-12-01 09:00'));

        return $request;
    }

    private function draft(User $applicant, string $title, string $createdAt): DataRequest
    {
        return new DataRequest($applicant, new DataRequestContent(
            title: $title,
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
        ), new \DateTimeImmutable($createdAt));
    }

    private function submitted(User $applicant, string $title, string $createdAt, string $submittedAt): DataRequest
    {
        $request = $this->draft($applicant, $title, $createdAt);
        $request->setMarking('submitted');
        $request->recordSubmission(new \DateTimeImmutable($submittedAt));

        return $request;
    }

    private function save(DataRequest $request): void
    {
        $this->em()->persist($request);
        $this->em()->flush();
    }

    private function repository(): DataRequestRepository
    {
        return self::getContainer()->get(DataRequestRepository::class);
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
