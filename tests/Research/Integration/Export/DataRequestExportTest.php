<?php

declare(strict_types=1);

namespace App\Tests\Research\Integration\Export;

use App\Research\Application\DataRequest\DataRequestDraft;
use App\Research\Application\DataRequest\DataRequestQueryService;
use App\Research\Application\DataRequest\DataRequestRefused;
use App\Research\Application\DataRequest\DataRequestReleaseService;
use App\Research\Application\DataRequest\DataRequestReviewService;
use App\Research\Application\DataRequest\DataRequestService;
use App\Research\Application\Export\ExportStorageInterface;
use App\Research\Application\Message\CleanUpDataExportsMessage;
use App\Research\Domain\Entity\DataRequest;
use App\Research\Domain\Entity\DataRequestEvent;
use App\Research\Domain\Entity\DataRequestExportRun;
use App\Research\Domain\Entity\DataRequestRelease;
use App\Research\Domain\Enum\ExportRunStatus;
use App\Research\Domain\Enum\QueryKind;
use App\Research\Domain\Enum\ReleaseStatus;
use App\Research\Domain\Enum\VoteChoice;
use App\Research\Infrastructure\AccountRemoval\ResearchAccountRemovalParticipant;
use App\Research\Infrastructure\Scheduler\CleanUpDataExportsMessageHandler;
use App\Shared\Application\AccountRemoval\AccountRemovalParticipantInterface;
use App\Shared\Application\AccountRemoval\RemovedAccount;
use App\Shared\Infrastructure\Audit\AuditContext;
use App\User\Application\AccountRemoval\AccountRemovalFailedException;
use App\User\Application\AccountRemoval\AccountRemovalTrigger;
use App\User\Application\AdministrativeUser\AdministrativeUserService;
use App\User\Application\AdministrativeUser\UserNotDeletableException;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use App\User\Infrastructure\AccountRemoval\AccountRemover;
use App\User\Infrastructure\Repository\UserRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Release, export run, archive, download and cleanup of a data extract request on the fixture of ExportFixtureTrait
 * (ADR 045). The Messenger transport is synchronous in tests, so starting the export runs it. Who may release, start,
 * revoke, retry and download is in DataRequestAccessTest, the states of releases and runs in DataRequestReleaseTest.
 *
 * Unless a test says otherwise, it is 2026-12-01 09:00: a release is valid until 2027-03-01 09:00, and an archive
 * provided now is downloadable until 2026-12-08 09:00. The exports directory starts and ends empty, because archives
 * carry the real file time, which the mocked clock does not move.
 */
#[ResetDatabase]
final class DataRequestExportTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use ExportFixtureTrait;
    use Factories;

    private const string URBAN = "SELECT h.location, count(*) AS allocations, array_agg(DISTINCT a.hospital_id) AS _hospital_ids FROM allocation a JOIN hospital h ON h.id = a.hospital_id WHERE h.location = 'Urban' GROUP BY h.location";
    private const string TOTAL = 'SELECT count(*) AS allocations, array_agg(DISTINCT a.hospital_id) AS _hospital_ids FROM allocation a';
    private const string BY_LOCATION = 'SELECT h.location, count(*) AS allocations, array_agg(DISTINCT a.hospital_id) AS _hospital_ids FROM allocation a JOIN hospital h ON h.id = a.hospital_id GROUP BY h.location ORDER BY h.location';
    private const string FAILING = 'SELECT count(*) / 0 AS broken, array_agg(DISTINCT a.hospital_id) AS _hospital_ids FROM allocation a';

    private User $applicant;

    private User $admin;

    /**
     * An orphan archive and a working directory last changed on 2026-12-07 09:00.
     *
     * @return iterable<string, array{string, bool}>
     */
    public static function orphanAge(): iterable
    {
        yield 'younger than a day' => ['2026-12-08 08:59', true];
        yield 'older than a day' => ['2026-12-08 09:30', false];
    }

    /**
     * Steps the service refuses on release 1 before any export.
     *
     * @return iterable<string, array{\Closure(DataRequestReleaseService, DataRequestRelease, User, User): mixed}>
     */
    public static function refusedStepsOnARelease(): iterable
    {
        yield 'the applicant releases' => [static fn (DataRequestReleaseService $releases, DataRequestRelease $release, User $applicant): DataRequestRelease => $releases->release($applicant, $release->getRequest(), false)];
        yield 'the applicant revokes' => [static fn (DataRequestReleaseService $releases, DataRequestRelease $release, User $applicant) => $releases->revoke($applicant, $release, 'Mine.')];
        yield 'the release expires within its three months' => [static fn (DataRequestReleaseService $releases, DataRequestRelease $release) => $releases->expireRelease($release)];
    }

    /**
     * Steps the service refuses on the available run of release 1.
     *
     * @return iterable<string, array{\Closure(DataRequestReleaseService, DataRequestExportRun, User, User): mixed}>
     */
    public static function refusedStepsOnAnAvailableRun(): iterable
    {
        yield 'the release is exported a second time' => [static fn (DataRequestReleaseService $releases, DataRequestExportRun $run, User $applicant) => $releases->start($applicant, $run->getRelease())];
        yield 'the run expires within its seven days' => [static fn (DataRequestReleaseService $releases, DataRequestExportRun $run) => $releases->expire($run)];
        yield 'a run that did not fail is tried again' => [static fn (DataRequestReleaseService $releases, DataRequestExportRun $run, User $applicant, User $admin) => $releases->retry($admin, $run)];
        yield 'another participant downloads' => [static fn (DataRequestReleaseService $releases, DataRequestExportRun $run): string => $releases->download(UserFactory::new()->asParticipant()->create(), $run)];
    }

    #[\Override]
    protected function setUp(): void
    {
        self::mockTime('2026-12-01 09:00');
        $this->emptyExportsDirectory();
        $this->applicant = UserFactory::new()->asParticipant()->create(['locale' => 'de']);
        $this->admin = UserFactory::new()->asAdmin()->create();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->emptyExportsDirectory();
        parent::tearDown();
    }

    public function testTheStartedExportProvidesTheArchiveForSevenDays(): void
    {
        $this->seedHospitals();
        $release = $this->released(['total' => self::TOTAL]);

        $this->releases()->start($this->applicant, $release);

        $run = $this->exportRun($release);
        self::assertSame(ExportRunStatus::Available, $run->getStatus());
        self::assertEquals(new \DateTimeImmutable('2026-12-08 09:00'), $run->getAvailableUntil());
    }

    public function testTheInternalRecordCountsRowsAndHospitalsPerFileAndNamesTheRecipient(): void
    {
        $this->seedHospitals();
        $release = $this->released(['urban' => self::URBAN, 'total' => self::TOTAL]);

        $this->releases()->start($this->applicant, $release);

        $record = $this->exportRun($release)->getRecord();
        $files = array_column($record['files'], null, 'file');
        // Urban: 4 allocations from 4 hospitals; total: 6 allocations from all 5 hospitals.
        self::assertSame([1, 4], [$files['urban.csv']['rows'], $files['urban.csv']['hospitals']]);
        self::assertSame([['hospitals' => 4, 'groups' => 1]], $files['urban.csv']['groups_by_hospitals']);
        self::assertSame([1, 5], [$files['total.csv']['rows'], $files['total.csv']['hospitals']]);
        self::assertSame(5, $record['data_state']['imports']);
        self::assertSame($this->applicant->getUsername(), $record['recipient']);
    }

    public function testTheArchiveHoldsACsvPerQueryAndAManifestWithoutUserNames(): void
    {
        $run = $this->availableRun(['urban' => self::URBAN, 'total' => self::TOTAL]);

        $archive = new \PharData($this->releases()->download($this->applicant, $run));

        $folder = $this->folder($run);
        self::assertSame("location,allocations\nUrban,4\n", file_get_contents($archive[$folder.'/urban.csv']->getPathname()));
        self::assertSame("allocations\n6\n", file_get_contents($archive[$folder.'/total.csv']->getPathname()));
        $manifest = json_decode((string) file_get_contents($archive[$folder.'/manifest.json']->getPathname()), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(['urban.csv', 'total.csv'], array_column($manifest['files'], 'file'));
        self::assertSame(hash('sha256', "allocations\n6\n"), $manifest['files'][1]['sha256']);
        self::assertStringNotContainsString((string) $this->applicant->getUsername(), (string) json_encode($manifest));
    }

    public function testTheReadmeIsWrittenInTheRecipientsLanguage(): void
    {
        $run = $this->availableRun(['urban' => self::URBAN]);

        $archive = new \PharData($this->releases()->download($this->applicant, $run));

        $readme = (string) file_get_contents($archive[$this->folder($run).'/LIESMICH.txt']->getPathname());
        self::assertStringContainsString('Antrag Nr. '.$run->getRelease()->getRequest()->getId(), $readme);
        self::assertStringContainsString('1 Zeile aus 4 Kliniken', $readme);
        self::assertStringContainsString('Zitiervorschlag', $readme);
    }

    public function testTextCellsAndColumnNamesAreProtectedAgainstFormulasButNumbersStayNumbers(): void
    {
        $run = $this->availableRun(['cells' => "SELECT '=1+1' AS label, -42 AS delta, count(*) AS \"=allocations\", array_agg(DISTINCT a.hospital_id) AS _hospital_ids FROM allocation a"]);

        $archive = new \PharData($this->releases()->download($this->applicant, $run));

        self::assertSame("label,delta,'=allocations\n'=1+1,-42,6\n", file_get_contents($archive[$this->folder($run).'/cells.csv']->getPathname()));
    }

    public function testADownloadIsRecorded(): void
    {
        $run = $this->availableRun(['total' => self::TOTAL]);

        $this->releases()->download($this->admin, $run);

        self::assertCount(1, $run->getDownloads());
        self::assertSame($this->admin, $run->getDownloads()[0]->getUser());
    }

    public function testTheCleanupExpiresAnExportAfterItsSevenDaysAndRemovesTheArchive(): void
    {
        $run = $this->availableRun(['total' => self::TOTAL]);
        $archive = (string) $run->getArchiveFile();
        self::mockTime('2026-12-08 09:30');

        $this->cleanUp();

        self::assertSame(ExportRunStatus::Expired, $run->getStatus());
        self::assertNull($run->getArchiveFile());
        self::assertNull($this->storage()->path($archive));
    }

    #[DataProvider('orphanAge')]
    public function testTheCleanupRemovesAnArchiveNoRunRefersToOnceItIsADayOld(string $now, bool $kept): void
    {
        $orphan = $this->exportsDirectory().'/ffffffffffffffffffffffffffffffff.tar.gz';
        new Filesystem()->dumpFile($orphan, 'x');
        touch($orphan, new \DateTimeImmutable('2026-12-07 09:00')->getTimestamp());
        self::mockTime($now);

        $this->cleanUp();

        self::assertSame($kept, file_exists($orphan));
    }

    #[DataProvider('orphanAge')]
    public function testTheCleanupRemovesAWorkingDirectoryOfAnInterruptedRunOnceItIsADayOld(string $now, bool $kept): void
    {
        $leftover = $this->exportsDirectory().'/work/run-999-1';
        new Filesystem()->mkdir($leftover, 0o700);
        touch($leftover, new \DateTimeImmutable('2026-12-07 09:00')->getTimestamp());
        self::mockTime($now);

        $this->cleanUp();

        self::assertSame($kept, is_dir($leftover));
    }

    public function testAReleaseWithConditionsDoesNotStartUnlessTheRecipientAcceptsThem(): void
    {
        $release = $this->released(['total' => self::TOTAL], "Nur für den bewilligten Zweck.\nKeine Weitergabe.");

        $this->expectExceptionObject(new DataRequestRefused(DataRequestRefused::CONDITIONS_NOT_ACCEPTED));

        $this->releases()->start($this->applicant, $release);
    }

    public function testTheAcceptedConditionsAreNamedInTheReadmeAndTheManifest(): void
    {
        $this->seedHospitals();
        $release = $this->released(['total' => self::TOTAL], "Nur für den bewilligten Zweck.\nKeine Weitergabe.");
        $this->releases()->start($this->applicant, $release, null, true);
        $run = $this->exportRun($release);

        $archive = new \PharData($this->releases()->download($this->applicant, $run));

        $readme = (string) file_get_contents($archive[$this->folder($run).'/LIESMICH.txt']->getPathname());
        self::assertStringContainsString("Von der Empfänger:in angenommene Auflagen:\n  Nur für den bewilligten Zweck.\n  Keine Weitergabe.", $readme);
        $manifest = json_decode((string) file_get_contents($archive[$this->folder($run).'/manifest.json']->getPathname()), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame("Nur für den bewilligten Zweck.\nKeine Weitergabe.", $manifest['conditions']);
    }

    public function testTheWithdrawalCancelsTheExportAndRemovesTheArchive(): void
    {
        $run = $this->availableRun(['total' => self::TOTAL]);
        $archive = (string) $run->getArchiveFile();
        $this->releases()->download($this->applicant, $run);
        $request = $run->getRelease()->getRequest();

        self::getContainer()->get(DataRequestService::class)->withdraw($this->applicant, $request);

        self::assertSame(ExportRunStatus::Cancelled, $run->getStatus());
        self::assertNull($this->storage()->path($archive));
        self::assertSame('export_cancelled', $this->lastEvent($request)->getType()->value);
        self::assertCount(1, $run->getDownloads(), 'earlier downloads stay recorded');
    }

    public function testTheAccountRemovalRemovesTheArchiveOnlyAfterItsCommit(): void
    {
        $run = $this->availableRun(['total' => self::TOTAL]);
        $archive = (string) $run->getArchiveFile();

        self::getContainer()->get(AccountRemover::class)->remove($this->applicant, AccountRemovalTrigger::Admin, $this->admin);

        self::assertNull($this->storage()->path($archive));
        self::assertSame(ExportRunStatus::Cancelled->value, $this->storedRunStatus($run));
    }

    public function testAFailedAccountRemovalKeepsTheArchiveOfTheRolledBackWithdrawal(): void
    {
        // #2504: the research step withdraws the request, then a later step fails and the removal rolls back.
        $run = $this->availableRun(['total' => self::TOTAL]);
        $archive = (string) $run->getArchiveFile();
        $releaseStatus = fn (): mixed => self::getContainer()->get(Connection::class)->fetchOne('SELECT status FROM data_request_release WHERE id = ?', [$run->getRelease()->getId()]);
        $releaseStatusBefore = $releaseStatus();
        $failing = new class implements AccountRemovalParticipantInterface {
            #[\Override]
            public function key(): string
            {
                return 'failing';
            }

            #[\Override]
            public function removeForAccount(RemovedAccount $account): array
            {
                throw new \RuntimeException('Step failed.');
            }
        };
        $container = self::getContainer();
        $remover = new AccountRemover(
            $container->get(ManagerRegistry::class),
            $container->get(EntityManagerInterface::class),
            $container->get(UserRepository::class),
            $container->get(AuditContext::class),
            $container->get(UserPasswordHasherInterface::class),
            $container->get(ClockInterface::class),
            [$container->get(ResearchAccountRemovalParticipant::class), $failing],
        );

        try {
            $remover->remove($this->applicant, AccountRemovalTrigger::Admin, $this->admin);
            self::fail('The removal must fail.');
        } catch (AccountRemovalFailedException) {
        }

        self::assertNotNull($this->storage()->path($archive), 'the archive is still there');
        self::assertSame(ExportRunStatus::Available->value, $this->storedRunStatus($run), 'the run is available again');
        self::assertSame($releaseStatusBefore, $releaseStatus(), 'the release keeps its status');
    }

    public function testARefusedHardDeleteKeepsTheArchiveOfTheRolledBackWithdrawal(): void
    {
        // The hard delete runs the same participants; the applicant's request still refers to the account, so the
        // delete is refused and rolled back after the research step (#2504).
        $run = $this->availableRun(['total' => self::TOTAL]);
        $archive = (string) $run->getArchiveFile();

        try {
            self::getContainer()->get(AdministrativeUserService::class)->delete($this->applicant);
            self::fail('The delete must be refused.');
        } catch (UserNotDeletableException) {
        }

        self::assertNotNull($this->storage()->path($archive), 'the archive is still there');
        self::assertSame(ExportRunStatus::Available->value, $this->storedRunStatus($run));
    }

    public function testAnExportFinishedAfterAChangeElsewhereProvidesNothing(): void
    {
        $this->seedHospitals();
        $release = $this->released(['total' => self::TOTAL]);
        $run = $release->startExport($this->applicant, new \DateTimeImmutable('2026-12-01 09:00'), 'en');
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->flush();
        $this->releases()->claim($run);
        // Another process, for example the withdrawal, changed the run while it was running.
        $entityManager->getConnection()->executeStatement('UPDATE data_request_export_run SET lock_version = lock_version + 1 WHERE id = ?', [$run->getId()]);

        $this->releases()->execute($run);

        self::assertSame([], glob($this->exportsDirectory().'/*.tar.gz') ?: [], 'the packed archive is removed again');
        self::assertSame('running', $entityManager->getConnection()->fetchOne('SELECT status FROM data_request_export_run WHERE id = ?', [$run->getId()]), 'nothing was provided');
    }

    public function testAnAdministratorRevokesAReleaseAndTheTimelineNamesTheReason(): void
    {
        $release = $this->released(['total' => self::TOTAL]);

        $this->releases()->revoke($this->admin, $release, 'The wrong query version was released.');

        $event = $this->lastEvent($release->getRequest());
        self::assertSame(ReleaseStatus::Revoked, $release->getStatus());
        self::assertSame('release_revoked', $event->getType()->value);
        self::assertSame('The wrong query version was released.', $event->getDetails()['reason']);
    }

    public function testARevocationNeedsAReason(): void
    {
        $release = $this->released(['total' => self::TOTAL]);

        $this->expectExceptionObject(new DataRequestRefused(DataRequestRefused::REASON_REQUIRED));

        $this->releases()->revoke($this->admin, $release, ' ');
    }

    public function testTheCleanupExpiresAReleaseUnusedForThreeMonths(): void
    {
        $release = $this->released(['total' => self::TOTAL]);
        self::mockTime('2027-03-01 09:00');

        $this->cleanUp();

        self::assertSame(ReleaseStatus::Expired, $release->getStatus());
        self::assertSame('release_expired', $this->lastEvent($release->getRequest())->getType()->value);
    }

    /**
     * @param \Closure(DataRequestReleaseService, DataRequestRelease, User, User): mixed $step
     */
    #[DataProvider('refusedStepsOnARelease')]
    public function testTheServiceRefusesAStepOnARelease(\Closure $step): void
    {
        $release = $this->released(['total' => self::TOTAL]);

        $this->expectExceptionObject(new DataRequestRefused(DataRequestRefused::NOT_ALLOWED));

        $step($this->releases(), $release, $this->applicant, $this->admin);
    }

    /**
     * @param \Closure(DataRequestReleaseService, DataRequestExportRun, User, User): mixed $step
     */
    #[DataProvider('refusedStepsOnAnAvailableRun')]
    public function testTheServiceRefusesAStepOnAnAvailableRun(\Closure $step): void
    {
        $run = $this->availableRun(['total' => self::TOTAL]);

        $this->expectExceptionObject(new DataRequestRefused(DataRequestRefused::NOT_ALLOWED));

        $step($this->releases(), $run, $this->applicant, $this->admin);
    }

    public function testARunThatIsNotQueuedIsNotTakenOverAgain(): void
    {
        $run = $this->availableRun(['total' => self::TOTAL]);

        $claimed = $this->releases()->claim($run);

        self::assertFalse($claimed);
    }

    public function testAnAdministratorMayTryTheRunOfAReleaseAgain(): void
    {
        $run = $this->failedRun();

        $allowed = $this->releases()->canRetry($this->admin, $run->getRelease());

        self::assertTrue($allowed);
    }

    public function testAGroupBelowTheMinimumBlocksTheExport(): void
    {
        $this->seedHospitals();
        $release = $this->released(['by_location' => self::BY_LOCATION]);

        $this->releases()->start($this->applicant, $release);

        $run = $this->exportRun($release);
        $file = $run->getRecord()['files'][0];
        self::assertSame(ExportRunStatus::Blocked, $run->getStatus());
        self::assertNull($run->getArchiveFile());
        self::assertSame(1, $file['below_minimum']);
        self::assertSame([['location' => 'Rural', 'allocations' => 2]], $file['below_minimum_rows']);
        self::assertSame([['hospitals' => 1, 'groups' => 1], ['hospitals' => 4, 'groups' => 1]], $file['groups_by_hospitals']);
        self::assertSame('internal', $this->lastEvent($release->getRequest())->getVisibility()->value);
    }

    public function testAQueryLeftOutOfTheReleaseIsNotExported(): void
    {
        $this->seedHospitals();
        $request = $this->approved(['urban' => self::URBAN, 'by_location' => self::BY_LOCATION]);
        $release = $this->releases()->release($this->admin, $request, false, ['urban']);

        $this->releases()->start($this->applicant, $release);

        $run = $this->exportRun($release);
        $released = array_values(array_filter($request->getEvents(), static fn (DataRequestEvent $event): bool => 'released' === $event->getType()->value));
        self::assertSame(ExportRunStatus::Available, $run->getStatus(), 'the query with the small group is not part of it');
        self::assertSame(['urban.csv'], array_column($run->getRecord()['files'], 'file'));
        self::assertSame('by_location', $released[0]->getDetails()['excluded']);
    }

    public function testAFailingQueryFailsTheRunWithTheDatabaseError(): void
    {
        $this->seedHospitals();
        $release = $this->released(['broken' => self::FAILING]);

        $this->releases()->start($this->applicant, $release);

        $run = $this->exportRun($release);
        self::assertSame(ExportRunStatus::Failed, $run->getStatus());
        self::assertStringContainsString('division by zero', (string) $run->getError());
    }

    public function testTheApplicantDoesNotTryAFailedRunAgain(): void
    {
        $run = $this->failedRun();

        $this->expectExceptionObject(new DataRequestRefused(DataRequestRefused::NOT_ALLOWED));

        $this->releases()->retry($this->applicant, $run);
    }

    public function testAFailedRunIsTriedAgainInTheSameRunWithoutLeavingWorkingFiles(): void
    {
        $run = $this->failedRun();

        $this->releases()->retry($this->admin, $run);

        self::assertSame(ExportRunStatus::Failed, $run->getStatus(), 'the query still fails');
        self::assertSame(2, $run->getAttempts());
        self::assertSame($run, $run->getRelease()->getRun());
        self::assertSame([], glob($this->exportsDirectory().'/work/*') ?: []);
    }

    public function testSingleCasesAreNotReleasedWithoutTheConfirmation(): void
    {
        $request = $this->withSingleCases();

        $this->expectExceptionObject(new DataRequestRefused(DataRequestRefused::RELEASE_INVALID));

        $this->releases()->release($this->admin, $request, false);
    }

    public function testConfirmedSingleCasesAreExportedOneRowPerAllocation(): void
    {
        $this->seedHospitals();
        $release = $this->releases()->release($this->admin, $this->withSingleCases(), true);

        $this->releases()->start($this->applicant, $release);

        $run = $this->exportRun($release);
        self::assertSame(ExportRunStatus::Available, $run->getStatus());
        self::assertSame(6, $run->getRecord()['files'][0]['rows']);
    }

    /**
     * An approved request of the applicant with the given aggregated queries, all checked.
     *
     * @param array<string, string> $queries name => SQL
     */
    private function approved(array $queries): DataRequest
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
        $member = UserFactory::new()->asBoardMember()->create();
        $review = self::getContainer()->get(DataRequestReviewService::class);
        $review->openRound($member, $request);
        $review->castVote($member, $request, VoteChoice::Approve, null);

        foreach ($queries as $name => $sql) {
            self::getContainer()->get(DataRequestQueryService::class)->add($this->admin, $request, $name, 'Description of '.$name.'.', QueryKind::Aggregated, $sql);
        }

        return $request;
    }

    /**
     * Release 1 of every query, for the applicant.
     *
     * @param array<string, string> $queries name => SQL
     */
    private function released(array $queries, ?string $conditions = null): DataRequestRelease
    {
        return $this->releases()->release($this->admin, $this->approved($queries), false, null, $conditions);
    }

    /**
     * The started export of release 1, on the seeded hospitals; downloadable until 2026-12-08 09:00.
     *
     * @param array<string, string> $queries name => SQL
     */
    private function availableRun(array $queries): DataRequestExportRun
    {
        $this->seedHospitals();
        $release = $this->released($queries);
        $this->releases()->start($this->applicant, $release);

        return $this->exportRun($release);
    }

    private function failedRun(): DataRequestExportRun
    {
        $this->seedHospitals();
        $release = $this->released(['broken' => self::FAILING]);
        $this->releases()->start($this->applicant, $release);

        return $this->exportRun($release);
    }

    private function withSingleCases(): DataRequest
    {
        $request = $this->approved([]);
        self::getContainer()->get(DataRequestQueryService::class)->add($this->admin, $request, 'cases', 'Allocations as single cases.', QueryKind::SingleCases, 'SELECT a.age, a.hospital_id AS _hospital_id FROM allocation a');

        return $request;
    }

    private function storedRunStatus(DataRequestExportRun $run): string
    {
        return (string) self::getContainer()->get(Connection::class)->fetchOne('SELECT status FROM data_request_export_run WHERE id = ?', [$run->getId()]);
    }

    private function cleanUp(): void
    {
        self::getContainer()->get(CleanUpDataExportsMessageHandler::class)(new CleanUpDataExportsMessage());
    }

    private function folder(DataRequestExportRun $run): string
    {
        return 'data-request-'.$run->getRelease()->getRequest()->getId().'-release-1';
    }

    private function exportRun(DataRequestRelease $release): DataRequestExportRun
    {
        $run = $release->getRun();
        self::assertInstanceOf(DataRequestExportRun::class, $run);

        return $run;
    }

    private function lastEvent(DataRequest $request): DataRequestEvent
    {
        $events = $request->getEvents();
        $event = end($events);
        self::assertInstanceOf(DataRequestEvent::class, $event);

        return $event;
    }

    private function exportsDirectory(): string
    {
        return (string) self::getContainer()->getParameter('app.research.exports_dir');
    }

    private function emptyExportsDirectory(): void
    {
        new Filesystem()->remove(glob($this->exportsDirectory().'/*') ?: []);
    }

    private function storage(): ExportStorageInterface
    {
        return self::getContainer()->get(ExportStorageInterface::class);
    }

    private function releases(): DataRequestReleaseService
    {
        return self::getContainer()->get(DataRequestReleaseService::class);
    }
}
