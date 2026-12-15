<?php

declare(strict_types=1);

namespace App\Tests\User\Integration\Infrastructure\AccountRemoval;

use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Entity\HospitalAssignmentRequest;
use App\Allocation\Domain\Enum\HospitalAssignmentReason;
use App\Allocation\Infrastructure\Factory\HospitalAccessGrantFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Notification\Infrastructure\Factory\NotificationFactory;
use App\Research\Application\DataRequest\DataRequestDraft;
use App\Research\Application\DataRequest\DataRequestService;
use App\Research\Domain\Entity\DataRequest;
use App\Research\Domain\Enum\DataRequestStatus;
use App\Shared\Application\AccountRemoval\AccountRemovalParticipantInterface;
use App\Shared\Application\AccountRemoval\RemovedAccount;
use App\Shared\Infrastructure\AccountRemoval\SharedAccountRemovalParticipant;
use App\Shared\Infrastructure\Audit\AuditContext;
use App\Shared\Infrastructure\Audit\Entity\AuditEntry;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Application\AccountRemoval\AccountRemovalFailedException;
use App\User\Application\AccountRemoval\AccountRemovalRefusedException;
use App\User\Application\AccountRemoval\AccountRemovalTrigger;
use App\User\Domain\Entity\TermsAcceptance;
use App\User\Domain\Entity\User;
use App\User\Domain\Enum\TermsAcceptanceKind;
use App\User\Domain\Factory\UserFactory;
use App\User\Infrastructure\AccountRemoval\AccountRemover;
use App\User\Infrastructure\Repository\UserRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\CoversClass;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Account removal by pseudonymisation in place (ADR 052, #553). One account "alice" with a few rows in other contexts,
 * one administrator "admin" who removes it; every expected value can be read from the fixture.
 */
#[CoversClass(AccountRemover::class)]
final class AccountRemoverTest extends DatabaseKernelTestCase
{
    use ClockSensitiveTrait;

    private const string REMOVED_AT = '2026-12-10 09:30:00';

    private Connection $connection;

    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        parent::setUp();
        self::mockTime(new \DateTimeImmutable(self::REMOVED_AT));
        $this->connection = self::getContainer()->get(Connection::class);
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
    }

    public function testTheAccountRowLosesEveryPersonalValueAndKeepsItsId(): void
    {
        [$alice, $admin] = $this->aliceAndAdmin();
        $aliceId = (int) $alice->getId();

        $this->remover()->remove($alice, AccountRemovalTrigger::Admin, $admin);

        $row = $this->connection->fetchAssociative('SELECT * FROM "user" WHERE id = :id', ['id' => $aliceId]);
        self::assertIsArray($row);
        self::assertSame('deleted-'.$aliceId, $row['username']);
        self::assertSame('deleted-'.$aliceId.'@deleted.invalid', $row['email']);
        self::assertNull($row['display_name']);
        self::assertNull($row['locale']);
        self::assertSame('[]', $row['roles']);
        self::assertFalse($row['is_enabled']);
        self::assertFalse($row['is_verified']);
        self::assertFalse($row['login_link_enabled']);
        self::assertFalse($row['receives_monthly_submission_reminder']);
        self::assertNull($row['totp_secret_encrypted']);
        self::assertSame('2026-12-10 09:30:00', $row['deleted_at']);
        self::assertSame('2026-11-01 10:00:00', $row['created_at']);

        $stored = $this->reload($aliceId);
        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        self::assertFalse($hasher->isPasswordValid($stored, 'password'));
        self::assertTrue($stored->isDeleted());
    }

    public function testPersonalStateIsDeletedAndReferencesStay(): void
    {
        [$alice, $admin] = $this->aliceAndAdmin();
        $aliceId = (int) $alice->getId();
        $hospital = HospitalFactory::createOne(['name' => 'Testklinikum', 'owner' => null, 'createdBy' => $alice]);
        HospitalAccessGrantFactory::createOne(['hospital' => $hospital, 'user' => $alice, 'createdBy' => $admin]);
        NotificationFactory::createOne(['recipient' => $alice]);
        $adminNotification = NotificationFactory::createOne(['recipient' => $admin, 'parameters' => ['username' => 'alice', 'hospitalName' => 'Testklinikum']]);
        $this->entityManager->persist(new TermsAcceptance($alice, TermsAcceptanceKind::Terms, '2026-11', 'de', null, new \DateTimeImmutable('2026-11-01 10:00:00')));
        $this->entityManager->persist(new TermsAcceptance($alice, TermsAcceptanceKind::UploadAuthority, '2026-11', 'de', str_repeat('a', 64), new \DateTimeImmutable('2026-11-02 10:00:00'), $hospital));
        $this->entityManager->flush();
        $this->connection->insert('data_table_preference', ['user_id' => $aliceId, 'table_key' => 'imports', 'configuration' => '{}', 'created_at' => '2026-11-03 10:00:00', 'updated_at' => '2026-11-03 10:00:00']);
        $this->connection->insert('user_whats_new_item_click', ['user_id' => $aliceId, 'release_key' => 'v0.3', 'item_key' => 'settings_overview', 'clicked_at' => '2026-11-03 11:00:00']);
        $this->connection->insert('feedback', [
            'category' => 'other', 'message' => 'Please add a filter.', 'status' => 'new', 'submitted_by_id' => $aliceId,
            'page_url' => '/explore', 'user_agent' => 'Firefox/140.0', 'created_at' => '2026-11-04 10:00:00',
        ]);

        $this->remover()->remove($alice, AccountRemovalTrigger::Admin, $admin);

        self::assertSame(0, $this->rows('hospital_access_grant WHERE user_id = '.$aliceId));
        self::assertSame(0, $this->rows('notification WHERE recipient_id = '.$aliceId));
        self::assertSame(0, $this->rows('data_table_preference WHERE user_id = '.$aliceId));
        self::assertSame(0, $this->rows('user_whats_new_item_click WHERE user_id = '.$aliceId));
        self::assertSame(0, $this->rows("terms_acceptance WHERE kind = 'terms'"));
        // The upload authority stays as proof of the hospital's uploads, with the pseudonymous account id.
        self::assertSame(1, $this->rows("terms_acceptance WHERE kind = 'upload_authority' AND user_id = ".$aliceId));
        // References stay: the hospital still names the removed account as its creator.
        self::assertSame($aliceId, (int) $this->connection->fetchOne('SELECT created_by_id FROM hospital WHERE id = :id', ['id' => $hospital->getId()]));
        // Other people's notifications lose the copied username, nothing else.
        $parameters = json_decode((string) $this->connection->fetchOne('SELECT parameters FROM notification WHERE id = :id', ['id' => $adminNotification->getId()]), true);
        self::assertSame(['username' => '', 'hospitalName' => 'Testklinikum'], $parameters);
        // Feedback keeps its message and loses the user agent.
        $feedback = $this->connection->fetchAssociative('SELECT message, user_agent FROM feedback WHERE submitted_by_id = :id', ['id' => $aliceId]);
        self::assertSame(['message' => 'Please add a filter.', 'user_agent' => null], $feedback);
    }

    public function testTheAuditLogKeepsTheEntriesWithoutTheRemovedValues(): void
    {
        [$alice, $admin] = $this->aliceAndAdmin();
        $aliceId = (int) $alice->getId();
        $this->auditEntry($alice, Hospital::class, '7', ['name' => ['old' => 'A', 'new' => 'B']], ['clientIp' => '192.0.2.10', 'userAgent' => 'Firefox/140.0', 'intent' => 'hospital.edited']);
        $this->auditEntry($admin, User::class, (string) $aliceId, [
            'email' => ['old' => 'alice@example.test', 'new' => 'alice@uni.example'],
            'displayName' => ['old' => null, 'new' => 'Alice Example'],
            'isEnabled' => ['old' => false, 'new' => true],
        ], ['clientIp' => '192.0.2.20']);

        $this->remover()->remove($alice, AccountRemovalTrigger::Admin, $admin);

        // The factories also wrote a `create` entry for each account; alice's loses its personal values (checked below).
        $entries = $this->connection->fetchAllAssociative("SELECT actor_id, entity_class, changes, metadata, intent, outcome FROM audit_log WHERE action <> 'create' ORDER BY id");
        self::assertCount(3, $entries);
        // The entry alice caused keeps actor, entity, intent and changes, but no IP address or user agent.
        self::assertSame($aliceId, $entries[0]['actor_id']);
        self::assertSame(['name' => ['old' => 'A', 'new' => 'B']], json_decode((string) $entries[0]['changes'], true));
        self::assertSame(['intent' => 'hospital.edited'], json_decode((string) $entries[0]['metadata'], true));
        // The entry about alice keeps the non-personal change; the admin's IP address stays (it is not alice's).
        self::assertSame([
            'email' => ['old' => null, 'new' => null],
            'displayName' => ['old' => null, 'new' => null],
            'isEnabled' => ['old' => false, 'new' => true],
        ], json_decode((string) $entries[1]['changes'], true));
        self::assertSame(['clientIp' => '192.0.2.20'], json_decode((string) $entries[1]['metadata'], true));
        // The removal entry: admin as actor, no removed value.
        self::assertSame($admin->getId(), $entries[2]['actor_id']);
        self::assertSame(User::class, $entries[2]['entity_class']);
        self::assertSame(AuditEntry::INTENT_USER_ACCOUNT_REMOVED, $entries[2]['intent']);
        self::assertSame(AuditEntry::OUTCOME_SUCCESS, $entries[2]['outcome']);
        $intentMetadata = json_decode((string) $entries[2]['metadata'], true)['intent_metadata'];
        self::assertSame('admin', $intentMetadata['trigger']);
        self::assertSame(AccountRemover::ROUTINE_VERSION, $intentMetadata['routine_version']);
        self::assertSame(1, $intentMetadata['steps']['account']['users']);
        self::assertArrayHasKey('shared', $intentMetadata['steps']);
        self::assertSame(['connection_metadata' => 1], $intentMetadata['steps']['audit']);
        // The erasure of the connection metadata is the last participant, right before the account row.
        self::assertSame(['audit', 'account'], \array_slice(array_keys($intentMetadata['steps']), -2));

        $all = (string) $this->connection->fetchOne("SELECT string_agg(changes::text || ' ' || COALESCE(metadata::text, ''), ' ') FROM audit_log");
        foreach (['alice', 'Alice Example', '192.0.2.10', 'Firefox/140.0'] as $removed) {
            self::assertStringNotContainsString($removed, $all);
        }
    }

    public function testImpersonationEntriesLoseTheCopiedUsername(): void
    {
        [$alice, $admin] = $this->aliceAndAdmin();
        $this->auditEntry($admin, User::class, (string) $alice->getId(), [], [
            'impersonatorUserId' => $admin->getId(), 'impersonatorUsername' => 'admin',
            'targetUserId' => $alice->getId(), 'targetUsername' => 'alice',
        ]);

        $this->remover()->remove($alice, AccountRemovalTrigger::Admin, $admin);

        $metadata = json_decode((string) $this->connection->fetchOne("SELECT metadata FROM audit_log WHERE jsonb_exists(metadata::jsonb, 'targetUserId')"), true);
        // jsonb orders the keys, so the comparison ignores the order.
        self::assertEquals([
            'impersonatorUserId' => $admin->getId(), 'impersonatorUsername' => 'admin',
            'targetUserId' => $alice->getId(), 'targetUsername' => null,
        ], $metadata);
    }

    public function testASelfRemovalRecordsNoConnectionMetadata(): void
    {
        [$alice] = $this->aliceAndAdmin();
        $context = self::getContainer()->get(AuditContext::class);
        $context->setClientIp('192.0.2.30');
        $context->setUserAgent('Firefox/140.0');

        $this->remover()->remove($alice, AccountRemovalTrigger::Self, $alice);

        $metadata = json_decode((string) $this->connection->fetchOne('SELECT metadata FROM audit_log WHERE intent = :intent', ['intent' => AuditEntry::INTENT_USER_ACCOUNT_REMOVED]), true);
        self::assertSame('self', $metadata['intent_metadata']['trigger']);
        self::assertArrayNotHasKey('clientIp', $metadata);
        self::assertArrayNotHasKey('userAgent', $metadata);
        self::assertSame($alice->getId(), (int) $this->connection->fetchOne('SELECT actor_id FROM audit_log WHERE intent = :intent', ['intent' => AuditEntry::INTENT_USER_ACCOUNT_REMOVED]));
    }

    public function testEntriesWrittenDuringTheRemovalAndThoseOfDeletedRequestsKeepNoPersonalValue(): void
    {
        [$alice] = $this->aliceAndAdmin();
        $aliceId = (int) $alice->getId();
        // Alice acts in her own requests: every entry the subscriber writes from here on carries her connection data.
        $context = self::getContainer()->get(AuditContext::class);
        $context->setActorUserId($aliceId);
        $context->setClientIp('192.0.2.40');
        $context->setUserAgent('Firefox/141.0');
        $dataRequest = $this->submittedDataRequest($alice);
        $assignmentRequest = new HospitalAssignmentRequest($alice, null, 'Klinikum Nordrand', HospitalAssignmentReason::Other, 'I lead the stroke unit.', 'Please call me back.', new \DateTimeImmutable('2026-11-20 10:00:00'));
        $this->entityManager->persist($assignmentRequest);
        $this->entityManager->flush();
        $assignmentRequestId = (string) $assignmentRequest->getId();

        $this->remover()->remove($alice, AccountRemovalTrigger::Self, $alice);

        // The withdrawal of the open data request wrote new entries with alice as actor during the removal.
        self::assertSame(DataRequestStatus::Withdrawn, $dataRequest->getStatus());
        self::assertGreaterThan(0, $this->rows("audit_log WHERE intent = 'research.data_request.withdrawn' AND actor_id = ".$aliceId));
        // None of alice's entries keeps IP address or user agent, neither the older ones nor those of the withdrawal.
        self::assertSame(0, $this->rows("audit_log WHERE actor_id = {$aliceId} AND metadata IS NOT NULL AND jsonb_exists_any(metadata::jsonb, ARRAY['clientIp', 'userAgent'])"));
        // The pending assignment request is deleted; its entries stay, with empty changes.
        self::assertSame(0, $this->rows('hospital_assignment_request WHERE requester_id = '.$aliceId));
        $changes = $this->connection->fetchFirstColumn('SELECT changes::text FROM audit_log WHERE entity_class = :class AND entity_id = :id', ['class' => HospitalAssignmentRequest::class, 'id' => $assignmentRequestId]);
        self::assertSame(['[]'], $changes);

        $all = (string) $this->connection->fetchOne("SELECT string_agg(changes::text || ' ' || COALESCE(metadata::text, ''), ' ') FROM audit_log");
        foreach (['192.0.2.40', 'Firefox/141.0', 'Klinikum Nordrand', 'I lead the stroke unit.', 'Please call me back.'] as $removed) {
            self::assertStringNotContainsString($removed, $all);
        }
    }

    public function testASecondRemovalChangesNothing(): void
    {
        [$alice, $admin] = $this->aliceAndAdmin();
        $remover = $this->remover();
        $remover->remove($alice, AccountRemovalTrigger::Admin, $admin);

        $remover->remove($this->reload((int) $alice->getId()), AccountRemovalTrigger::Admin, $admin);

        self::assertSame('deleted-'.$alice->getId(), $this->reload((int) $alice->getId())->getUsername());
        self::assertSame(1, $this->rows("audit_log WHERE intent = 'user.account_removed'"));
    }

    public function testTheOwnerOfAHospitalIsRefused(): void
    {
        [$alice, $admin] = $this->aliceAndAdmin();
        HospitalFactory::createOne(['owner' => $alice, 'createdBy' => $admin]);
        $this->entityManager->refresh($alice);

        try {
            $this->remover()->remove($alice, AccountRemovalTrigger::Admin, $admin);
            self::fail('The owner of a hospital must not be removed.');
        } catch (AccountRemovalRefusedException $exception) {
            self::assertSame(AccountRemovalRefusedException::HOSPITAL_OWNER, $exception->reason);
        }

        self::assertSame('alice', $this->reload((int) $alice->getId())->getUsername());
        self::assertSame(0, $this->rows("audit_log WHERE intent = 'user.account_removed'"));
    }

    public function testTheLastAdministratorIsRefused(): void
    {
        [, $admin] = $this->aliceAndAdmin();

        $this->expectExceptionObject(AccountRemovalRefusedException::lastAdministrator());

        $this->remover()->remove($admin, AccountRemovalTrigger::Self, $admin);
    }

    public function testTheOnlyEnabledAdministratorIsRefusedAlongsideADisabledOne(): void
    {
        [, $admin] = $this->aliceAndAdmin();
        UserFactory::new()->asAdmin()->create(['username' => 'disabled-admin', 'email' => 'disabled@example.test', 'isEnabled' => false]);

        $this->expectExceptionObject(AccountRemovalRefusedException::lastAdministrator());

        $this->remover()->remove($admin, AccountRemovalTrigger::Self, $admin);
    }

    public function testAFailedStepRollsEverythingBackAndIsRecorded(): void
    {
        [$alice, $admin] = $this->aliceAndAdmin();
        $aliceId = (int) $alice->getId();
        $this->connection->insert('data_table_preference', ['user_id' => $aliceId, 'table_key' => 'imports', 'configuration' => '{}', 'created_at' => '2026-11-03 10:00:00', 'updated_at' => '2026-11-03 10:00:00']);
        $failing = new class implements AccountRemovalParticipantInterface {
            public function key(): string
            {
                return 'failing';
            }

            public function removeForAccount(RemovedAccount $account): array
            {
                throw new \RuntimeException('Disk full.');
            }
        };

        try {
            $this->remover([self::getContainer()->get(SharedAccountRemovalParticipant::class), $failing])->remove($alice, AccountRemovalTrigger::Admin, $admin);
            self::fail('The removal must fail.');
        } catch (AccountRemovalFailedException $exception) {
            self::assertStringContainsString('"failing"', $exception->getMessage());
        }

        self::assertSame(1, $this->rows('data_table_preference WHERE user_id = '.$aliceId));
        self::assertSame('alice', $this->connection->fetchOne('SELECT username FROM "user" WHERE id = :id', ['id' => $aliceId]));
        $entry = $this->connection->fetchAssociative("SELECT outcome, metadata FROM audit_log WHERE intent = 'user.account_removed'");
        self::assertIsArray($entry);
        self::assertSame(AuditEntry::OUTCOME_FAILED, $entry['outcome']);
        self::assertSame('failing', json_decode((string) $entry['metadata'], true)['intent_metadata']['failed_step']);
    }

    /**
     * @return array{User, User}
     */
    private function aliceAndAdmin(): array
    {
        $alice = UserFactory::createOne([
            'username' => 'alice',
            'email' => 'alice@example.test',
            'displayName' => 'Alice Example',
            'locale' => 'de',
            'roles' => ['ROLE_USER', 'ROLE_PARTICIPANT'],
            'createdAt' => new \DateTimeImmutable('2026-11-01 10:00:00'),
        ]);
        $admin = UserFactory::new()->asAdmin()->create(['username' => 'admin', 'email' => 'admin@example.test']);

        return [$alice, $admin];
    }

    private function submittedDataRequest(User $applicant): DataRequest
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
        $request = $service->createDraft($applicant, $draft);
        $service->submit($applicant, $request);

        return $request;
    }

    /**
     * @param list<AccountRemovalParticipantInterface>|null $participants
     */
    private function remover(?array $participants = null): AccountRemover
    {
        $container = self::getContainer();
        if (null === $participants) {
            return $container->get(AccountRemover::class);
        }

        return new AccountRemover(
            $container->get(ManagerRegistry::class),
            $this->entityManager,
            $container->get(UserRepository::class),
            $container->get(AuditContext::class),
            $container->get(UserPasswordHasherInterface::class),
            $container->get(ClockInterface::class),
            $participants,
        );
    }

    /**
     * @param array<string, mixed> $changes
     * @param array<string, mixed> $metadata
     */
    private function auditEntry(User $actor, string $entityClass, string $entityId, array $changes, array $metadata): void
    {
        $this->entityManager->persist(new AuditEntry(new \DateTimeImmutable('2026-11-05 10:00:00'), 'req-1', $actor, 'http', 'update', $entityClass, $entityId, $changes, $metadata));
        $this->entityManager->flush();
    }

    private function rows(string $from): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM '.$from);
    }

    private function reload(int $id): User
    {
        $this->entityManager->clear();
        $user = $this->entityManager->find(User::class, $id);
        self::assertInstanceOf(User::class, $user);

        return $user;
    }
}
