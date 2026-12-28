<?php

declare(strict_types=1);

namespace App\Tests\Research\Unit\Domain\Entity;

use App\Research\Domain\Entity\DataRequest;
use App\Research\Domain\Entity\DataRequestExportRun;
use App\Research\Domain\Entity\DataRequestQueryVersion;
use App\Research\Domain\Entity\DataRequestRelease;
use App\Research\Domain\Enum\ExportRunStatus;
use App\Research\Domain\Enum\QueryKind;
use App\Research\Domain\Enum\ReleaseStatus;
use App\Research\Domain\Exception\DataRequestException;
use App\Research\Domain\ValueObject\DataRequestContent;
use App\User\Domain\Entity\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Rules of releases and export runs (ADR 045): what a release binds, who starts its one run, the states of the run and
 * the seven-day download period.
 *
 * Unless a test says otherwise, the release is created on 2026-12-01 09:00 (valid until 2027-03-01 09:00) and an
 * archive provided on 2026-12-01 09:00 is downloadable until 2026-12-08 09:00.
 */
final class DataRequestReleaseTest extends TestCase
{
    private const string AT = '2026-12-01 09:00';

    /**
     * Refused choices on a request with the checked aggregated query "q", the unchecked query "unchecked" and the
     * checked single-case query "cases".
     *
     * @return iterable<string, array{list<string>, bool, string}>
     */
    public static function refusedChoices(): iterable
    {
        yield 'a chosen version is not checked' => [['q', 'unchecked'], false, 'Every query version of a release must pass the allowlist check.'];
        yield 'an unknown name' => [['q', 'other'], false, 'A chosen query does not belong to this request.'];
        yield 'nothing chosen' => [[], false, 'A release needs at least one query.'];
        yield 'single cases without confirmation' => [['cases'], false, 'Single cases need the confirmation of coarse timestamps and age groups.'];
    }

    /**
     * Steps that a queued run refuses.
     *
     * @return iterable<string, array{\Closure(DataRequestExportRun): void, string}>
     */
    public static function stepsRefusedByAQueuedRun(): iterable
    {
        yield 'provide before running' => [static function (DataRequestExportRun $run): void {
            $run->provide('a.tar.gz', 1, 'x', [], new \DateTimeImmutable(self::AT));
        }, 'Only a running export finishes.'];
        yield 'retry without a failure' => [static function (DataRequestExportRun $run): void {
            $run->retry(new \DateTimeImmutable(self::AT));
        }, 'Only a failed export is tried again.'];
        yield 'expire without an archive' => [static function (DataRequestExportRun $run): void {
            $run->expire(new \DateTimeImmutable('2027-01-01'));
        }, 'Only an available export whose download period ended expires.'];
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function downloadPeriod(): iterable
    {
        yield 'one minute before the seven days end' => ['2026-12-08 08:59', true];
        yield 'when the seven days end' => ['2026-12-08 09:00', false];
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function availableRunHoldsTheNextRelease(): iterable
    {
        yield 'during the download period' => ['2026-12-05 00:00', true];
        yield 'after the download period' => ['2026-12-09 00:00', false];
    }

    public function testAReleaseBindsTheCheckedVersionForTheApplicant(): void
    {
        [$request, $applicant] = $this->approved();
        $admin = $this->user(2);

        $release = $request->release(null, false, $admin, new \DateTimeImmutable(self::AT));

        self::assertSame(1, $release->getNumber());
        self::assertSame($request, $release->getRequest());
        self::assertSame($applicant, $release->getRecipient());
        self::assertSame($admin, $release->getCreatedBy());
        self::assertEquals(new \DateTimeImmutable(self::AT), $release->getCreatedAt());
        self::assertSame(ReleaseStatus::Active, $release->getStatus());
        self::assertFalse($release->isSingleCasesConfirmed());
        self::assertSame([$request->getQueries()[0]->getCurrentVersion()], $release->getQueryVersions());
        self::assertNull($release->getRun());
    }

    public function testAReleaseIsValidForThreeMonths(): void
    {
        [$request] = $this->approved();

        $release = $request->release(null, false, null, new \DateTimeImmutable(self::AT));

        self::assertEquals(new \DateTimeImmutable('2027-03-01 09:00'), $release->getValidUntil());
    }

    public function testTheRequestFindsItsReleaseByNumber(): void
    {
        [$request] = $this->approved();
        $release = $request->release(null, false, null, new \DateTimeImmutable(self::AT));

        $found = $request->findRelease(1);

        self::assertSame($release, $found);
        self::assertSame($release, $request->getLatestRelease());
    }

    public function testAnUnknownReleaseNumberFindsNothing(): void
    {
        [$request] = $this->approved();
        $request->release(null, false, null, new \DateTimeImmutable(self::AT));

        $found = $request->findRelease(2);

        self::assertNull($found);
    }

    public function testTheAdministratorChoosesTheQueriesAndTheOthersAreNamed(): void
    {
        [$request] = $this->approved();
        $this->addCheckedQuery($request, 'small_groups');
        $request->addQuery('unchecked', 'Not checked', QueryKind::Aggregated, 'SELECT 3', null, new \DateTimeImmutable(self::AT));

        $release = $request->release(['q'], false, null, new \DateTimeImmutable(self::AT));

        self::assertSame(['q'], $this->queryNames($release));
        self::assertSame(['small_groups', 'unchecked'], $release->getExcludedQueries());
    }

    public function testByDefaultEveryCheckedQueryIsReleased(): void
    {
        [$request] = $this->approved();
        $request->addQuery('unchecked', 'Not checked', QueryKind::Aggregated, 'SELECT 3', null, new \DateTimeImmutable(self::AT));

        $release = $request->release(null, false, null, new \DateTimeImmutable(self::AT));

        self::assertSame(['q'], $this->queryNames($release));
        self::assertSame(['unchecked'], $release->getExcludedQueries());
    }

    /**
     * @param list<string> $queryNames
     */
    #[DataProvider('refusedChoices')]
    public function testAReleaseOfTheChosenQueriesIsRefused(array $queryNames, bool $singleCasesConfirmed, string $message): void
    {
        [$request] = $this->approved();
        $request->addQuery('unchecked', 'Not checked', QueryKind::Aggregated, 'SELECT 3', null, new \DateTimeImmutable(self::AT));
        $this->addCheckedQuery($request, 'cases', QueryKind::SingleCases);

        $this->expectException(DataRequestException::class);
        $this->expectExceptionMessageIsOrContains($message);

        $request->release($queryNames, $singleCasesConfirmed, null, new \DateTimeImmutable(self::AT));
    }

    public function testConfirmedSingleCasesAreReleased(): void
    {
        [$request] = $this->approvedWithoutQueries();
        $this->addCheckedQuery($request, 'cases', QueryKind::SingleCases);

        $release = $request->release(null, true, null, new \DateTimeImmutable(self::AT));

        self::assertTrue($release->isSingleCasesConfirmed());
    }

    public function testASecondReleaseIsRefusedWhileTheFirstIsOpen(): void
    {
        [$request] = $this->approved();
        $request->release(null, false, null, new \DateTimeImmutable(self::AT));

        $this->expectException(DataRequestException::class);
        $this->expectExceptionMessageIsOrContains('Another release of this request is still open.');

        $request->release(null, false, null, new \DateTimeImmutable(self::AT));
    }

    public function testARequestThatIsNotApprovedIsNotReleased(): void
    {
        $draft = new DataRequest($this->user(1), $this->content(), new \DateTimeImmutable(self::AT));

        $this->expectException(DataRequestException::class);
        $this->expectExceptionMessageIsOrContains('Only an approved request with an applicant is released.');

        $draft->release(null, false, null, new \DateTimeImmutable(self::AT));
    }

    public function testARequestWithoutQueriesIsNotReleased(): void
    {
        [$request] = $this->approvedWithoutQueries();

        $this->expectException(DataRequestException::class);
        $this->expectExceptionMessageIsOrContains('A release needs at least one query.');

        $request->release(null, false, null, new \DateTimeImmutable(self::AT));
    }

    public function testARequestWhoseOnlyQueryIsUncheckedIsNotReleased(): void
    {
        [$request] = $this->approvedWithoutQueries();
        $request->addQuery('q', 'Description', QueryKind::Aggregated, 'SELECT 1', null, new \DateTimeImmutable(self::AT));

        $this->expectException(DataRequestException::class);
        $this->expectExceptionMessageIsOrContains('No query of this request passes the allowlist check.');

        $request->release(null, false, null, new \DateTimeImmutable(self::AT));
    }

    public function testTheRecipientStartsTheOneRun(): void
    {
        [$request, $applicant] = $this->approved();
        $release = $request->release(null, false, null, new \DateTimeImmutable(self::AT));

        $run = $release->startExport($applicant, new \DateTimeImmutable('2026-12-02 09:00'), 'de');

        self::assertSame(ReleaseStatus::Used, $release->getStatus());
        self::assertSame($run, $release->getRun());
        self::assertSame($release, $run->getRelease());
        self::assertSame(ExportRunStatus::Queued, $run->getStatus());
        self::assertEquals(new \DateTimeImmutable('2026-12-02 09:00'), $run->getQueuedAt());
        self::assertSame('de', $run->getLocale());
    }

    public function testTheRecipientMayStartTheRunWithinThreeMonths(): void
    {
        [$request, $applicant] = $this->approved();
        $release = $request->release(null, false, null, new \DateTimeImmutable(self::AT));

        $startable = $release->isStartableBy($applicant, new \DateTimeImmutable('2027-03-01 08:59'));

        self::assertTrue($startable);
    }

    public function testTheRunMayNotBeStartedAfterThreeMonths(): void
    {
        [$request, $applicant] = $this->approved();
        $release = $request->release(null, false, null, new \DateTimeImmutable(self::AT));

        $startable = $release->isStartableBy($applicant, new \DateTimeImmutable('2027-03-01 09:00'));

        self::assertFalse($startable);
    }

    public function testAnotherUserMayNotStartTheRun(): void
    {
        [$request] = $this->approved();
        $release = $request->release(null, false, null, new \DateTimeImmutable(self::AT));

        $startable = $release->isStartableBy($this->user(3), new \DateTimeImmutable('2026-12-02 09:00'));

        self::assertFalse($startable);
    }

    public function testAnotherUserIsRefusedWhenStarting(): void
    {
        [$request] = $this->approved();
        $release = $request->release(null, false, null, new \DateTimeImmutable(self::AT));

        $this->expectException(DataRequestException::class);
        $this->expectExceptionMessageIsOrContains('Only the recipient starts the export of an active release.');

        $release->startExport($this->user(3), new \DateTimeImmutable('2026-12-02 09:00'), 'de');
    }

    public function testAReleaseHasOnlyOneRun(): void
    {
        [, $release, $applicant] = $this->queuedRun();

        $startable = $release->isStartableBy($applicant, new \DateTimeImmutable('2026-12-02 09:00'));

        self::assertFalse($startable);
    }

    public function testAQueuedRunHoldsTheNextRelease(): void
    {
        [, $release] = $this->queuedRun();

        $open = $release->isOpenAt(new \DateTimeImmutable('2026-12-02 09:00'));

        self::assertTrue($open);
    }

    /**
     * @param \Closure(DataRequestExportRun): void $step
     */
    #[DataProvider('stepsRefusedByAQueuedRun')]
    public function testAQueuedRunRefusesStepsOfOtherStates(\Closure $step, string $message): void
    {
        [$run] = $this->queuedRun();

        $this->expectException(DataRequestException::class);
        $this->expectExceptionMessageIsOrContains($message);

        $step($run);
    }

    public function testTheWorkerStartsAQueuedRun(): void
    {
        [$run] = $this->queuedRun();

        $run->start(new \DateTimeImmutable('2026-12-01 09:01'));

        self::assertSame(ExportRunStatus::Running, $run->getStatus());
        self::assertEquals(new \DateTimeImmutable('2026-12-01 09:01'), $run->getStartedAt());
        self::assertSame(1, $run->getAttempts());
    }

    public function testARunningRunDoesNotStartAgain(): void
    {
        $run = $this->runningRun();

        $this->expectException(DataRequestException::class);
        $this->expectExceptionMessageIsOrContains('Only a queued export starts.');

        $run->start(new \DateTimeImmutable('2026-12-01 09:02'));
    }

    public function testAFailedRunKeepsTheFirst2000CharactersOfTheError(): void
    {
        $run = $this->runningRun();

        $run->fail(str_repeat('x', 3000), ['files' => []], new \DateTimeImmutable('2026-12-01 09:02'));

        self::assertSame(ExportRunStatus::Failed, $run->getStatus());
        self::assertSame(str_repeat('x', 2000), $run->getError());
    }

    public function testAFailedRunDoesNotHoldTheNextRelease(): void
    {
        $run = $this->failedRun();

        $open = $run->getRelease()->isOpenAt(new \DateTimeImmutable('2026-12-01 09:03'));

        self::assertFalse($open);
    }

    public function testAFailedRunIsQueuedAgain(): void
    {
        $run = $this->failedRun();

        $run->retry(new \DateTimeImmutable('2026-12-01 10:00'));

        self::assertSame(ExportRunStatus::Queued, $run->getStatus());
        self::assertEquals(new \DateTimeImmutable('2026-12-01 10:00'), $run->getQueuedAt());
        self::assertNull($run->getFinishedAt());
    }

    public function testARetriedRunStartsWithoutTheOldErrorAndCountsTheAttempt(): void
    {
        $run = $this->failedRun();
        $run->retry(new \DateTimeImmutable('2026-12-01 10:00'));

        $run->start(new \DateTimeImmutable('2026-12-01 10:01'));

        self::assertNull($run->getError());
        self::assertSame(2, $run->getAttempts());
        self::assertEquals(new \DateTimeImmutable('2026-12-01 10:01'), $run->getStartedAt());
    }

    public function testARunProvidesTheArchive(): void
    {
        $run = $this->runningRun();

        $run->provide('0123456789abcdef0123456789abcdef.tar.gz', 512, str_repeat('a', 64), ['files' => [1]], new \DateTimeImmutable('2026-12-01 10:02'));

        self::assertSame(ExportRunStatus::Available, $run->getStatus());
        self::assertSame('0123456789abcdef0123456789abcdef.tar.gz', $run->getArchiveFile());
        self::assertSame(512, $run->getArchiveBytes());
        self::assertSame(str_repeat('a', 64), $run->getArchiveChecksum());
        self::assertSame(['files' => [1]], $run->getRecord());
        self::assertEquals(new \DateTimeImmutable('2026-12-01 10:02'), $run->getFinishedAt());
        self::assertEquals(new \DateTimeImmutable('2026-12-08 10:02'), $run->getAvailableUntil());
    }

    #[DataProvider('downloadPeriod')]
    public function testTheArchiveIsDownloadableForSevenDays(string $at, bool $expected): void
    {
        $run = $this->availableRun();

        $downloadable = $run->isDownloadableAt(new \DateTimeImmutable($at));

        self::assertSame($expected, $downloadable);
    }

    #[DataProvider('availableRunHoldsTheNextRelease')]
    public function testAnAvailableRunHoldsTheNextReleaseDuringTheDownloadPeriod(string $at, bool $expected): void
    {
        $run = $this->availableRun();

        $open = $run->getRelease()->isOpenAt(new \DateTimeImmutable($at));

        self::assertSame($expected, $open);
    }

    public function testADownloadIsRecorded(): void
    {
        $run = $this->availableRun();
        $user = $this->user(1);

        $run->recordDownload($user, new \DateTimeImmutable('2026-12-02 00:00'));

        $download = $run->getDownloads()[0];
        self::assertSame($run, $download->getRun());
        self::assertSame($user, $download->getUser());
        self::assertEquals(new \DateTimeImmutable('2026-12-02 00:00'), $download->getDownloadedAt());
        self::assertNull($download->getId(), 'stored only with the run');
    }

    public function testAnAvailableRunDoesNotExpireBeforeItsPeriodEnds(): void
    {
        $run = $this->availableRun();

        $this->expectException(DataRequestException::class);
        $this->expectExceptionMessageIsOrContains('Only an available export whose download period ended expires.');

        $run->expire(new \DateTimeImmutable('2026-12-08 08:59'));
    }

    public function testAnAvailableRunExpiresAfterItsPeriodAndHandsOverTheArchive(): void
    {
        $run = $this->availableRun();

        $archive = $run->expire(new \DateTimeImmutable('2026-12-08 09:00'));

        self::assertSame('0123456789abcdef0123456789abcdef.tar.gz', $archive);
        self::assertSame(ExportRunStatus::Expired, $run->getStatus());
        self::assertNull($run->getArchiveFile());
    }

    public function testAnExpiredRunDoesNotExpireAgain(): void
    {
        $run = $this->availableRun();
        $run->expire(new \DateTimeImmutable('2026-12-08 09:00'));

        $this->expectException(DataRequestException::class);
        $this->expectExceptionMessageIsOrContains('Only an available export whose download period ended expires.');

        $run->expire(new \DateTimeImmutable('2026-12-09 00:00'));
    }

    public function testABlockedRunProvidesNothing(): void
    {
        $run = $this->runningRun();

        $run->block(['files' => []], new \DateTimeImmutable(self::AT));

        self::assertSame(ExportRunStatus::Blocked, $run->getStatus());
        self::assertNull($run->getArchiveBytes());
        self::assertNull($run->getAvailableUntil());
        self::assertFalse($run->isDownloadableAt(new \DateTimeImmutable(self::AT)));
    }

    public function testTheConditionsAreKeptTrimmedWithUnixLineBreaks(): void
    {
        [$request] = $this->approved();

        $release = $request->release(null, false, null, new \DateTimeImmutable(self::AT), "  Purpose only.\r\nNo sharing.  ");

        self::assertSame("Purpose only.\nNo sharing.", $release->getConditions());
    }

    public function testBlankConditionsMeanNone(): void
    {
        [$request] = $this->approved();

        $release = $request->release(null, false, null, new \DateTimeImmutable(self::AT), "  \n ");

        self::assertNull($release->getConditions());
    }

    public function testTheRecipientMustAcceptTheConditionsWhenStarting(): void
    {
        [$request, $applicant] = $this->approved();
        $release = $request->release(null, false, null, new \DateTimeImmutable(self::AT), 'Purpose only.');

        $this->expectException(DataRequestException::class);
        $this->expectExceptionMessageIsOrContains('The recipient accepts the conditions before the export starts.');

        $release->startExport($applicant, new \DateTimeImmutable('2026-12-02 09:00'), 'de');
    }

    public function testAcceptingTheConditionsRecordsTheTimeAndTheWording(): void
    {
        [$request, $applicant] = $this->approved();
        $release = $request->release(null, false, null, new \DateTimeImmutable(self::AT), "Purpose only.\nNo sharing.");

        $release->startExport($applicant, new \DateTimeImmutable('2026-12-02 09:00'), 'de', true);

        self::assertEquals(new \DateTimeImmutable('2026-12-02 09:00'), $release->getConditionsAcceptedAt());
        self::assertSame(hash('sha256', "Purpose only.\nNo sharing."), $release->getConditionsAcceptedChecksum());
    }

    public function testARevocationNeedsAReason(): void
    {
        [$request] = $this->approved();
        $release = $request->release(null, false, null, new \DateTimeImmutable(self::AT));

        $this->expectException(DataRequestException::class);
        $this->expectExceptionMessageIsOrContains('Only an active release is revoked, with a reason.');

        $release->revoke('  ', new \DateTimeImmutable(self::AT));
    }

    public function testARevokedReleaseKeepsTheReasonAndTheEnd(): void
    {
        [$request] = $this->approved();
        $release = $request->release(null, false, null, new \DateTimeImmutable(self::AT));

        $release->revoke('Wrong query version.', new \DateTimeImmutable('2026-12-03 09:00'));

        self::assertSame(ReleaseStatus::Revoked, $release->getStatus());
        self::assertSame('Wrong query version.', $release->getRevocationReason());
        self::assertEquals(new \DateTimeImmutable('2026-12-03 09:00'), $release->getEndedAt());
    }

    public function testARevokedReleaseCannotBeStarted(): void
    {
        [$request, $applicant] = $this->approved();
        $release = $request->release(null, false, null, new \DateTimeImmutable(self::AT));
        $release->revoke('Wrong query version.', new \DateTimeImmutable('2026-12-03 09:00'));

        $startable = $release->isStartableBy($applicant, new \DateTimeImmutable('2026-12-04 00:00'));

        self::assertFalse($startable);
    }

    public function testARevokedReleaseDoesNotHoldTheNextRelease(): void
    {
        [$request] = $this->approved();
        $release = $request->release(null, false, null, new \DateTimeImmutable(self::AT));
        $release->revoke('Wrong query version.', new \DateTimeImmutable('2026-12-03 09:00'));

        $open = $release->isOpenAt(new \DateTimeImmutable('2026-12-04 00:00'));

        self::assertFalse($open);
    }

    public function testARevokedReleaseIsNotRevokedAgain(): void
    {
        [$request] = $this->approved();
        $release = $request->release(null, false, null, new \DateTimeImmutable(self::AT));
        $release->revoke('Wrong query version.', new \DateTimeImmutable('2026-12-03 09:00'));

        $this->expectException(DataRequestException::class);
        $this->expectExceptionMessageIsOrContains('Only an active release is revoked, with a reason.');

        $release->revoke('Again.', new \DateTimeImmutable('2026-12-04 00:00'));
    }

    public function testAReleaseDoesNotExpireWithinThreeMonths(): void
    {
        [$request] = $this->approved();
        $release = $request->release(null, false, null, new \DateTimeImmutable(self::AT));

        $this->expectException(DataRequestException::class);
        $this->expectExceptionMessageIsOrContains('Only an active release whose three months passed expires.');

        $release->expire(new \DateTimeImmutable('2027-03-01 08:59'));
    }

    public function testAReleaseExpiresAfterThreeMonthsWithoutAReason(): void
    {
        [$request] = $this->approved();
        $release = $request->release(null, false, null, new \DateTimeImmutable(self::AT));

        $release->expire(new \DateTimeImmutable('2027-03-01 09:00'));

        self::assertSame(ReleaseStatus::Expired, $release->getStatus());
        self::assertEquals(new \DateTimeImmutable('2027-03-01 09:00'), $release->getEndedAt());
        self::assertNull($release->getRevocationReason());
    }

    public function testAnExpiredReleaseDoesNotExpireAgain(): void
    {
        [$request] = $this->approved();
        $release = $request->release(null, false, null, new \DateTimeImmutable(self::AT));
        $release->expire(new \DateTimeImmutable('2027-03-01 09:00'));

        $this->expectException(DataRequestException::class);
        $this->expectExceptionMessageIsOrContains('Only an active release whose three months passed expires.');

        $release->expire(new \DateTimeImmutable('2027-03-02 00:00'));
    }

    public function testTheWithdrawalRevokesAnActiveReleaseWithoutAReason(): void
    {
        [$request] = $this->approved();
        $release = $request->release(null, false, null, new \DateTimeImmutable(self::AT));

        $archive = $release->endWithWithdrawal(new \DateTimeImmutable('2026-12-02 00:00'));

        self::assertNull($archive);
        self::assertSame(ReleaseStatus::Revoked, $release->getStatus());
        self::assertNull($release->getRevocationReason(), 'no reason of an administrator');
    }

    public function testTheWithdrawalCancelsAnAvailableExportAndHandsOverTheArchive(): void
    {
        $run = $this->availableRun();

        $archive = $run->getRelease()->endWithWithdrawal(new \DateTimeImmutable('2026-12-02 00:00'));

        self::assertSame('0123456789abcdef0123456789abcdef.tar.gz', $archive);
        self::assertSame(ExportRunStatus::Cancelled, $run->getStatus());
        self::assertNull($run->getArchiveFile());
        self::assertFalse($run->isDownloadableAt(new \DateTimeImmutable('2026-12-02 00:00')));
    }

    public function testACancelledRunStaysCancelled(): void
    {
        $run = $this->availableRun();
        $run->cancel(new \DateTimeImmutable('2026-12-02 00:00'));

        $archive = $run->cancel(new \DateTimeImmutable('2026-12-03 00:00'));

        self::assertNull($archive);
        self::assertSame(ExportRunStatus::Cancelled, $run->getStatus());
    }

    /**
     * An approved request of applicant 1 with the checked aggregated query "q".
     *
     * @return array{DataRequest, User}
     */
    private function approved(): array
    {
        [$request, $applicant] = $this->approvedWithoutQueries();
        $this->addCheckedQuery($request, 'q');

        return [$request, $applicant];
    }

    /**
     * @return array{DataRequest, User}
     */
    private function approvedWithoutQueries(): array
    {
        $applicant = $this->user(1);
        $request = new DataRequest($applicant, $this->content(), new \DateTimeImmutable('2026-11-30 09:00'));
        $request->setMarking('approved');

        return [$request, $applicant];
    }

    private function addCheckedQuery(DataRequest $request, string $name, QueryKind $kind = QueryKind::Aggregated): void
    {
        $request->addQuery($name, 'Description', $kind, 'SELECT 1', null, new \DateTimeImmutable('2026-11-30 10:00'))
            ->getCurrentVersion()
            ->recordCheck([], new \DateTimeImmutable('2026-11-30 10:00'));
    }

    /**
     * The run of release 1, queued by the applicant on 2026-12-01 09:00.
     *
     * @return array{DataRequestExportRun, DataRequestRelease, User}
     */
    private function queuedRun(): array
    {
        [$request, $applicant] = $this->approved();
        $release = $request->release(null, false, null, new \DateTimeImmutable(self::AT));

        return [$release->startExport($applicant, new \DateTimeImmutable(self::AT), 'de'), $release, $applicant];
    }

    private function runningRun(): DataRequestExportRun
    {
        [$run] = $this->queuedRun();
        $run->start(new \DateTimeImmutable('2026-12-01 09:01'));

        return $run;
    }

    private function failedRun(): DataRequestExportRun
    {
        $run = $this->runningRun();
        $run->fail('timeout', ['files' => []], new \DateTimeImmutable('2026-12-01 09:02'));

        return $run;
    }

    /** Provided on 2026-12-01 09:00, downloadable until 2026-12-08 09:00. */
    private function availableRun(): DataRequestExportRun
    {
        $run = $this->runningRun();
        $run->provide('0123456789abcdef0123456789abcdef.tar.gz', 1, 'x', [], new \DateTimeImmutable(self::AT));

        return $run;
    }

    /**
     * @return list<string>
     */
    private function queryNames(DataRequestRelease $release): array
    {
        return array_map(static fn (DataRequestQueryVersion $version): string => $version->getQuery()->getName(), $release->getQueryVersions());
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
