<?php

declare(strict_types=1);

namespace App\Tests\Research\Unit\Application\DataRequest;

use App\Research\Application\DataRequest\DataRequestAccess;
use App\Research\Domain\Entity\DataRequest;
use App\Research\Domain\Entity\DataRequestExportRun;
use App\Research\Domain\Entity\DataRequestQueryVersion;
use App\Research\Domain\Entity\DataRequestRelease;
use App\Research\Domain\Enum\QueryKind;
use App\Research\Domain\Enum\Visibility;
use App\Research\Domain\ValueObject\DataRequestContent;
use App\User\Domain\Entity\User;
use App\User\Domain\Security\UserRole;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Role\RoleHierarchy;

/**
 * Who may read, write and do what on a data extract request (ADR 045).
 *
 * The request belongs to user 1. User 5 is a Board member excluded from it. A release is created on 2026-12-01 09:00
 * (valid until 2027-03-01 09:00); its archive, provided at the same time, is downloadable until 2026-12-08 09:00.
 * Roles follow a role hierarchy in which ROLE_TEST_HEAD inherits ROLE_ADMIN and ROLE_TEST_CHAIR inherits
 * ROLE_BOARD_MEMBER.
 */
#[CoversClass(DataRequestAccess::class)]
final class DataRequestAccessTest extends TestCase
{
    private const int APPLICANT = 1;
    private const int BOARD_MEMBER = 2;
    private const int ADMIN = 3;
    private const int PARTICIPANT = 4;
    private const int EXCLUDED_BOARD_MEMBER = 5;
    private const string RELEASED_AT = '2026-12-01 09:00';
    private const string HEAD = 'ROLE_TEST_HEAD';
    private const string CHAIR = 'ROLE_TEST_CHAIR';

    private DataRequestAccess $access;

    #[\Override]
    protected function setUp(): void
    {
        $this->access = new DataRequestAccess(new RoleHierarchy([
            self::HEAD => [UserRole::ADMIN],
            self::CHAIR => [UserRole::BOARD_MEMBER],
        ]));
    }

    /**
     * @return iterable<string, array{int, list<string>, list<Visibility>}>
     */
    public static function readableLevels(): iterable
    {
        yield 'an administrator' => [self::ADMIN, [UserRole::ADMIN], [Visibility::Internal, Visibility::Private, Visibility::Public]];
        yield 'a role that inherits the administrator role' => [self::ADMIN, [self::HEAD], [Visibility::Internal, Visibility::Private, Visibility::Public]];
        yield 'a Board member' => [self::BOARD_MEMBER, [UserRole::BOARD_MEMBER], [Visibility::Internal, Visibility::Private, Visibility::Public]];
        yield 'a role that inherits the Board member role' => [self::BOARD_MEMBER, [self::CHAIR], [Visibility::Internal, Visibility::Private, Visibility::Public]];
        yield 'an excluded Board member' => [self::EXCLUDED_BOARD_MEMBER, [UserRole::BOARD_MEMBER], [Visibility::Public]];
        yield 'a Board member who is the applicant' => [self::APPLICANT, [UserRole::BOARD_MEMBER], [Visibility::Private, Visibility::Public]];
        yield 'the applicant' => [self::APPLICANT, [UserRole::PARTICIPANT], [Visibility::Private, Visibility::Public]];
        yield 'another participant' => [self::PARTICIPANT, [UserRole::PARTICIPANT], [Visibility::Public]];
    }

    /**
     * @return iterable<string, array{int, list<string>, list<Visibility>}>
     */
    public static function writableLevels(): iterable
    {
        yield 'an administrator' => [self::ADMIN, [UserRole::ADMIN], [Visibility::Internal, Visibility::Private, Visibility::Public]];
        yield 'a Board member' => [self::BOARD_MEMBER, [UserRole::BOARD_MEMBER], [Visibility::Internal, Visibility::Private, Visibility::Public]];
        yield 'an excluded Board member' => [self::EXCLUDED_BOARD_MEMBER, [UserRole::BOARD_MEMBER], []];
        yield 'a Board member who is the applicant' => [self::APPLICANT, [UserRole::BOARD_MEMBER], [Visibility::Private, Visibility::Public]];
        yield 'the applicant' => [self::APPLICANT, [UserRole::PARTICIPANT], [Visibility::Private, Visibility::Public]];
        yield 'another participant' => [self::PARTICIPANT, [UserRole::PARTICIPANT], []];
    }

    /**
     * @return iterable<string, array{int, list<string>}>
     */
    public static function writersOfADraft(): iterable
    {
        yield 'an administrator' => [self::ADMIN, [UserRole::ADMIN]];
        yield 'the applicant' => [self::APPLICANT, [UserRole::PARTICIPANT]];
    }

    /**
     * @return iterable<string, array{int, list<string>, bool}>
     */
    public static function commenters(): iterable
    {
        yield 'the applicant' => [self::APPLICANT, [UserRole::PARTICIPANT], true];
        yield 'another participant' => [self::PARTICIPANT, [UserRole::PARTICIPANT], false];
    }

    /**
     * @return iterable<string, array{int, list<string>, bool}>
     */
    public static function checkers(): iterable
    {
        yield 'an administrator' => [self::ADMIN, [UserRole::ADMIN], true];
        yield 'a Board member' => [self::BOARD_MEMBER, [UserRole::BOARD_MEMBER], true];
        yield 'a role that inherits the Board member role' => [self::BOARD_MEMBER, [self::CHAIR], true];
        yield 'an excluded Board member' => [self::EXCLUDED_BOARD_MEMBER, [UserRole::BOARD_MEMBER], false];
        yield 'a Board member who is the applicant' => [self::APPLICANT, [UserRole::BOARD_MEMBER], false];
        yield 'another participant' => [self::PARTICIPANT, [UserRole::PARTICIPANT], false];
    }

    /**
     * @return iterable<string, array{int, list<string>, string, bool}>
     */
    public static function queryManagers(): iterable
    {
        yield 'an administrator, approved' => [self::ADMIN, [UserRole::ADMIN], 'approved', true];
        yield 'an administrator, before the approval' => [self::ADMIN, [UserRole::ADMIN], 'in_review', false];
        yield 'a role that inherits the administrator role, approved' => [self::ADMIN, [self::HEAD], 'approved', true];
        yield 'a Board member, approved' => [self::BOARD_MEMBER, [UserRole::BOARD_MEMBER], 'approved', false];
    }

    /**
     * @return iterable<string, array{int, list<string>, bool}>
     */
    public static function releasers(): iterable
    {
        yield 'an administrator' => [self::ADMIN, [UserRole::ADMIN], true];
        yield 'a role that inherits the administrator role' => [self::ADMIN, [self::HEAD], true];
        yield 'a Board member' => [self::BOARD_MEMBER, [UserRole::BOARD_MEMBER], false];
        yield 'the applicant' => [self::APPLICANT, [UserRole::PARTICIPANT], false];
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function nextReleaseAfterAnActiveOne(): iterable
    {
        yield 'within the three months of the open release' => ['2027-03-01 08:59', false];
        yield 'when the open release ends' => ['2027-03-01 09:00', true];
    }

    /**
     * @return iterable<string, array{int, list<string>, bool}>
     */
    public static function revokers(): iterable
    {
        yield 'an administrator' => [self::ADMIN, [UserRole::ADMIN], true];
        yield 'the applicant' => [self::APPLICANT, [UserRole::PARTICIPANT], false];
    }

    /**
     * @return iterable<string, array{int, list<string>, bool}>
     */
    public static function retriers(): iterable
    {
        yield 'an administrator' => [self::ADMIN, [UserRole::ADMIN], true];
        yield 'the applicant' => [self::APPLICANT, [UserRole::PARTICIPANT], false];
    }

    /**
     * @return iterable<string, array{int, list<string>, string, bool}>
     */
    public static function downloaders(): iterable
    {
        yield 'the recipient, one minute before the seven days end' => [self::APPLICANT, [UserRole::PARTICIPANT], '2026-12-08 08:59', true];
        yield 'the recipient, when the seven days end' => [self::APPLICANT, [UserRole::PARTICIPANT], '2026-12-08 09:00', false];
        yield 'an administrator' => [self::ADMIN, [UserRole::ADMIN], '2026-12-02 09:00', true];
        yield 'a Board member' => [self::BOARD_MEMBER, [UserRole::BOARD_MEMBER], '2026-12-02 09:00', false];
    }

    /**
     * @param list<string>     $roles
     * @param list<Visibility> $expected
     */
    #[DataProvider('readableLevels')]
    public function testTheReaderReadsTheLevelsOfTheirRole(int $id, array $roles, array $expected): void
    {
        $request = $this->submitted();

        $levels = $this->access->readableLevels($this->user($id, $roles), $request);

        self::assertSame($expected, $levels);
    }

    /**
     * @param list<string>     $roles
     * @param list<Visibility> $expected
     */
    #[DataProvider('writableLevels')]
    public function testTheWriterWritesTheLevelsOfTheirRole(int $id, array $roles, array $expected): void
    {
        $request = $this->submitted();

        $levels = $this->access->writableLevels($this->user($id, $roles), $request);

        self::assertSame($expected, $levels);
    }

    /**
     * @param list<string> $roles
     */
    #[DataProvider('writersOfADraft')]
    public function testNobodyWritesOnADraft(int $id, array $roles): void
    {
        $draft = $this->draft();

        $levels = $this->access->writableLevels($this->user($id, $roles), $draft);

        self::assertSame([], $levels);
    }

    /**
     * @param list<string> $roles
     */
    #[DataProvider('commenters')]
    public function testWhoWritesAnyLevelComments(int $id, array $roles, bool $expected): void
    {
        $request = $this->submitted();

        $allowed = $this->access->canComment($this->user($id, $roles), $request);

        self::assertSame($expected, $allowed);
    }

    /**
     * @param list<string> $roles
     */
    #[DataProvider('checkers')]
    public function testBoardMembersAndAdministratorsCheckUnlessTheyAreTheApplicantOrExcluded(int $id, array $roles, bool $expected): void
    {
        $request = $this->submitted();

        $allowed = $this->access->canCheck($this->user($id, $roles), $request);

        self::assertSame($expected, $allowed);
    }

    public function testExclusionsAreRecordedForBoardMembersWhoAreNeitherTheApplicantNorExcluded(): void
    {
        $request = $this->submitted();
        $member = $this->user(self::BOARD_MEMBER, [UserRole::BOARD_MEMBER]);

        $excludable = $this->access->excludableMembers($request, [
            $member,
            $this->user(self::APPLICANT, [UserRole::BOARD_MEMBER]),
            $this->user(self::EXCLUDED_BOARD_MEMBER, [UserRole::BOARD_MEMBER]),
        ]);

        self::assertSame([$member], $excludable);
    }

    /**
     * @param list<string> $roles
     */
    #[DataProvider('queryManagers')]
    public function testAdministratorsManageTheQueriesOfAnApprovedRequest(int $id, array $roles, string $marking, bool $expected): void
    {
        $request = $this->submitted();
        $request->setMarking($marking);

        $allowed = $this->access->canManageQueries($this->user($id, $roles), $request);

        self::assertSame($expected, $allowed);
    }

    /**
     * @param list<string> $roles
     */
    #[DataProvider('releasers')]
    public function testAdministratorsReleaseAnApprovedRequestWithACheckedQuery(int $id, array $roles, bool $expected): void
    {
        $request = $this->approved();
        $this->addCheckedQuery($request, 'q');

        $allowed = $this->access->canRelease($this->user($id, $roles), $request, new \DateTimeImmutable(self::RELEASED_AT));

        self::assertSame($expected, $allowed);
    }

    public function testARequestThatIsNotApprovedIsNotReleased(): void
    {
        $request = $this->submitted();
        $this->addCheckedQuery($request, 'q');

        $allowed = $this->access->canRelease($this->admin(), $request, new \DateTimeImmutable(self::RELEASED_AT));

        self::assertFalse($allowed);
    }

    public function testARequestWithoutQueriesIsNotReleased(): void
    {
        $request = $this->approved();

        $allowed = $this->access->canRelease($this->admin(), $request, new \DateTimeImmutable(self::RELEASED_AT));

        self::assertFalse($allowed);
    }

    public function testARequestWhoseOnlyQueryIsUncheckedIsNotReleased(): void
    {
        $request = $this->approved();
        $this->addUncheckedQuery($request, 'q');

        $allowed = $this->access->canRelease($this->admin(), $request, new \DateTimeImmutable(self::RELEASED_AT));

        self::assertFalse($allowed);
    }

    /** One checked query is enough; the unchecked ones are left out of the release. */
    public function testARequestWithOneCheckedAndOneUncheckedQueryIsReleased(): void
    {
        $request = $this->approved();
        $this->addCheckedQuery($request, 'q');
        $this->addUncheckedQuery($request, 'unchecked');

        $allowed = $this->access->canRelease($this->admin(), $request, new \DateTimeImmutable(self::RELEASED_AT));

        self::assertTrue($allowed);
    }

    #[DataProvider('nextReleaseAfterAnActiveOne')]
    public function testTheNextReleaseWaitsUntilTheOpenOneEnds(string $at, bool $expected): void
    {
        $release = $this->release();

        $allowed = $this->access->canRelease($this->admin(), $release->getRequest(), new \DateTimeImmutable($at));

        self::assertSame($expected, $allowed);
    }

    /**
     * @param list<string> $roles
     */
    #[DataProvider('revokers')]
    public function testAdministratorsRevokeAnActiveRelease(int $id, array $roles, bool $expected): void
    {
        $release = $this->release();

        $allowed = $this->access->canRevoke($this->user($id, $roles), $release);

        self::assertSame($expected, $allowed);
    }

    public function testAReleaseWhoseExportStartedIsNotRevoked(): void
    {
        $run = $this->queuedRun();

        $allowed = $this->access->canRevoke($this->admin(), $run->getRelease());

        self::assertFalse($allowed);
    }

    /**
     * @param list<string> $roles
     */
    #[DataProvider('retriers')]
    public function testAdministratorsRetryTheRunOfARelease(int $id, array $roles, bool $expected): void
    {
        $run = $this->queuedRun();

        $allowed = $this->access->canRetry($this->user($id, $roles), $run->getRelease());

        self::assertSame($expected, $allowed);
    }

    public function testAReleaseWithoutARunIsNotRetried(): void
    {
        $release = $this->release();

        $allowed = $this->access->canRetry($this->admin(), $release);

        self::assertFalse($allowed);
    }

    /**
     * @param list<string> $roles
     */
    #[DataProvider('downloaders')]
    public function testTheRecipientAndAdministratorsDownloadDuringTheDownloadPeriod(int $id, array $roles, string $at, bool $expected): void
    {
        $run = $this->availableRun();

        $allowed = $this->access->canDownload($this->user($id, $roles), $run, new \DateTimeImmutable($at));

        self::assertSame($expected, $allowed);
    }

    public function testAQueuedRunIsNotDownloaded(): void
    {
        $run = $this->queuedRun();

        $allowed = $this->access->canDownload($this->user(self::APPLICANT, [UserRole::PARTICIPANT]), $run, new \DateTimeImmutable('2026-12-02 09:00'));

        self::assertFalse($allowed);
    }

    private function draft(): DataRequest
    {
        return new DataRequest($this->user(self::APPLICANT, [UserRole::PARTICIPANT]), $this->content(), new \DateTimeImmutable('2026-11-30 09:00'));
    }

    /** Submitted on 2026-11-30 10:00, in review; Board member 5 is excluded. */
    private function submitted(): DataRequest
    {
        $request = $this->draft();
        $request->recordSubmission(new \DateTimeImmutable('2026-11-30 10:00'));
        $request->setMarking('in_review');
        $request->exclude($this->user(self::EXCLUDED_BOARD_MEMBER, [UserRole::BOARD_MEMBER]), 'Advises the applicant.', null, new \DateTimeImmutable('2026-11-30 11:00'));

        return $request;
    }

    private function approved(): DataRequest
    {
        $request = $this->submitted();
        $request->setMarking('approved');

        return $request;
    }

    private function addCheckedQuery(DataRequest $request, string $name): void
    {
        $this->addUncheckedQuery($request, $name)->recordCheck([], new \DateTimeImmutable('2026-11-30 12:00'));
    }

    private function addUncheckedQuery(DataRequest $request, string $name): DataRequestQueryVersion
    {
        return $request->addQuery($name, 'Description', QueryKind::Aggregated, 'SELECT 1', null, new \DateTimeImmutable('2026-11-30 12:00'))->getCurrentVersion();
    }

    /** Release 1 of an approved request with the checked query "q", for the applicant. */
    private function release(): DataRequestRelease
    {
        $request = $this->approved();
        $this->addCheckedQuery($request, 'q');

        return $request->release(null, false, null, new \DateTimeImmutable(self::RELEASED_AT));
    }

    private function queuedRun(): DataRequestExportRun
    {
        return $this->release()->startExport($this->user(self::APPLICANT, [UserRole::PARTICIPANT]), new \DateTimeImmutable(self::RELEASED_AT), 'de');
    }

    /** Downloadable until 2026-12-08 09:00. */
    private function availableRun(): DataRequestExportRun
    {
        $run = $this->queuedRun();
        $run->start(new \DateTimeImmutable(self::RELEASED_AT));
        $run->provide('0123456789abcdef0123456789abcdef.tar.gz', 1, 'x', [], new \DateTimeImmutable(self::RELEASED_AT));

        return $run;
    }

    private function admin(): User
    {
        return $this->user(self::ADMIN, [UserRole::ADMIN]);
    }

    /**
     * @param list<string> $roles
     */
    private function user(int $id, array $roles): User
    {
        $user = new User();
        new \ReflectionProperty(User::class, 'id')->setValue($user, $id);
        $user->setRoles($roles);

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
