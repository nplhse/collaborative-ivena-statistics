<?php

declare(strict_types=1);

namespace App\Tests\User\Integration\AdministrativeUser;

use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Analytics\Application\RequestTracking\AnalyticsUserKeyGenerator;
use App\Content\Infrastructure\Factory\PostCommentFactory;
use App\Content\Infrastructure\Factory\PostFactory;
use App\Shared\Application\AccountRemoval\AccountRemovalParticipantInterface;
use App\Shared\Application\AccountRemoval\RemovedAccount;
use App\Shared\Domain\Entity\CookieConsent;
use App\Shared\Infrastructure\Audit\AuditContext;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\Tests\User\Support\AlwaysAvailableRegistrationIdentityChecker;
use App\User\Application\AdministrativeUser\AdministrativeUserService;
use App\User\Application\AdministrativeUser\AdministrativeUserValidationException;
use App\User\Application\AdministrativeUser\CreateUserInput;
use App\User\Application\AdministrativeUser\IdentityTakenException;
use App\User\Application\AdministrativeUser\LastAdministratorException;
use App\User\Application\AdministrativeUser\UserNotDeletableException;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use App\User\Domain\Security\UserRole;
use App\User\Infrastructure\AdministrativeUser\DoctrineAdministrativeUserService;
use App\User\Infrastructure\Query\AccountHistoryQuery;
use App\User\Infrastructure\Registration\RegistrationIdentityGuard;
use App\User\Infrastructure\Repository\UserRepository;
use App\User\Infrastructure\Security\LoginFailure\LoginFailureRecorder;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

use function Zenstruck\Foundry\Persistence\refresh;

final class DoctrineAdministrativeUserServiceTest extends DatabaseKernelTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        self::bootKernel();
    }

    public function testCreatePersistsEnabledVerifiedUser(): void
    {
        $user = $this->service()->create(new CreateUserInput(
            username: 'alice',
            email: 'alice@example.test',
            plainPassword: 'super-secret-password',
            grantAdmin: false,
        ));

        self::assertTrue($user->isEnabled());
        self::assertTrue($user->isVerified());
        self::assertNotContains(UserRole::ADMIN, $user->getRoles());
    }

    public function testCreateRejectsWeakPassword(): void
    {
        $this->expectException(AdministrativeUserValidationException::class);

        $this->service()->create(new CreateUserInput(
            username: 'alice',
            email: 'alice@example.test',
            plainPassword: 'short',
            grantAdmin: false,
        ));
    }

    public function testCreateRejectsTakenIdentity(): void
    {
        UserFactory::createOne([
            'username' => 'alice',
            'email' => 'alice@example.test',
        ]);

        $this->expectException(IdentityTakenException::class);

        $this->service()->create(new CreateUserInput(
            username: 'alice',
            email: 'other@example.test',
            plainPassword: 'super-secret-password',
            grantAdmin: false,
        ));
    }

    public function testCreateMapsUniqueConstraintRaceToIdentityTaken(): void
    {
        UserFactory::createOne([
            'username' => 'alice',
            'email' => 'alice@example.test',
        ]);

        try {
            $this->serviceWithAlwaysAvailableIdentity()->create(new CreateUserInput(
                username: 'alice',
                email: 'other@example.test',
                plainPassword: 'super-secret-password',
                grantAdmin: false,
            ));
            self::fail('Expected IdentityTakenException when the unique constraint races.');
        } catch (IdentityTakenException) {
        }

        $repository = self::getContainer()->get(UserRepository::class);
        self::assertInstanceOf(UserRepository::class, $repository);
        self::assertSame(1, $repository->count(['username' => 'alice']));
    }

    public function testFindByIdReturnsTheUserOrNull(): void
    {
        $alice = UserFactory::createOne([
            'username' => 'alice',
            'email' => 'alice@example.test',
        ]);

        $found = $this->service()->findById((int) $alice->getId());

        self::assertInstanceOf(User::class, $found);
        self::assertSame('alice', $found->getUsername());
        self::assertNull($this->service()->findById((int) $alice->getId() + 1000));
    }

    public function testPromoteGrantsTheAdminRoleWithAnAuditEntry(): void
    {
        $user = UserFactory::createOne([
            'username' => 'alice',
            'email' => 'alice@example.test',
        ]);

        $this->service()->promoteToAdmin($user);

        refresh($user);
        self::assertContains(UserRole::ADMIN, $user->getRoles());
        self::assertSame(1, $this->promotionAuditEntries());
    }

    public function testPromoteOfAnAdministratorChangesNothing(): void
    {
        $user = UserFactory::new()->asAdmin()->create([
            'username' => 'alice',
            'email' => 'alice@example.test',
        ]);

        $this->service()->promoteToAdmin($user);

        refresh($user);
        self::assertContains(UserRole::ADMIN, $user->getRoles());
        // No flush, so no audit entry for a promotion that did not happen.
        self::assertSame(0, $this->promotionAuditEntries());
    }

    public function testDemoteThrowsForLastAdministrator(): void
    {
        $user = UserFactory::new()->asAdmin()->create([
            'username' => 'alice',
            'email' => 'alice@example.test',
        ]);

        $this->expectException(LastAdministratorException::class);
        $this->service()->demoteFromAdmin($user);
    }

    public function testADisabledAdministratorDoesNotCountAsAnotherAdministrator(): void
    {
        $alice = UserFactory::new()->asAdmin()->create(['username' => 'alice', 'email' => 'alice@example.test']);
        UserFactory::new()->asAdmin()->create(['username' => 'bob', 'email' => 'bob@example.test', 'isEnabled' => false]);

        try {
            $this->service()->demoteFromAdmin($alice);
            self::fail('The only enabled administrator must not be demoted.');
        } catch (LastAdministratorException) {
        }

        $this->expectExceptionMessageIsOrContains(UserNotDeletableException::LAST_ADMINISTRATOR);
        $this->service()->delete($alice);
    }

    public function testADisabledAdministratorMayBeDeletedWhileAnActiveOneRemains(): void
    {
        UserFactory::new()->asAdmin()->create(['username' => 'alice', 'email' => 'alice@example.test']);
        $bob = UserFactory::new()->asAdmin()->create(['username' => 'bob', 'email' => 'bob@example.test', 'isEnabled' => false]);
        $bobId = $bob->getId();

        $this->service()->delete($bob);

        self::assertNull(self::getContainer()->get(UserRepository::class)->find($bobId));
    }

    public function testDemoteIsNoOpWhenUserIsNotAdmin(): void
    {
        $user = UserFactory::createOne([
            'username' => 'alice',
            'email' => 'alice@example.test',
        ]);

        $this->service()->demoteFromAdmin($user);

        refresh($user);
        self::assertNotContains(UserRole::ADMIN, $user->getRoles());
    }

    public function testDeleteThrowsForLastAdministrator(): void
    {
        $user = UserFactory::new()->asAdmin()->create([
            'username' => 'alice',
            'email' => 'alice@example.test',
        ]);

        $this->expectException(UserNotDeletableException::class);
        $this->expectExceptionMessageIsOrContains(UserNotDeletableException::LAST_ADMINISTRATOR);
        $this->service()->delete($user);
    }

    public function testDeleteThrowsWhenUserOwnsHospitals(): void
    {
        $user = UserFactory::createOne([
            'username' => 'alice',
            'email' => 'alice@example.test',
        ]);
        HospitalFactory::createOne([
            'owner' => $user,
            'name' => 'Owned Hospital',
        ]);

        $this->expectException(UserNotDeletableException::class);
        $this->expectExceptionMessageIsOrContains(UserNotDeletableException::OWNS_HOSPITALS);
        $this->service()->delete($user);
    }

    /**
     * ADR 052, section 7: an account with history is not deleted but removed by pseudonymisation; the refusal names
     * every reference.
     */
    public function testDeleteRefusesAnAccountWithHistory(): void
    {
        $alice = UserFactory::createOne(['username' => 'alice', 'email' => 'alice@example.test']);
        $bob = UserFactory::createOne(['username' => 'bob', 'email' => 'bob@example.test']);
        HospitalFactory::createOne(['owner' => $bob, 'createdBy' => $alice, 'name' => 'Referenced Hospital']);
        $post = PostFactory::createOne(['title' => 'Written by alice', 'slug' => 'written-by-alice', 'createdBy' => $alice, 'updatedBy' => $bob]);
        PostCommentFactory::createOne(['post' => $post, 'author' => $alice, 'createdBy' => $alice, 'updatedBy' => $alice, 'content' => 'Still here']);

        try {
            $this->service()->delete($alice);
            self::fail('Expected UserNotDeletableException for an account with history.');
        } catch (UserNotDeletableException $exception) {
            // The factories may also let alice create master data (state, category, tags); that is history as well.
            foreach (['hospital.created_by_id', 'post.created_by_id', 'post_comment.author_id', 'post_comment.created_by_id', 'post_comment.updated_by_id'] as $reference) {
                self::assertStringContainsString($reference.': 1', $exception->getMessage());
            }
        }

        self::assertSame(1, self::getContainer()->get(UserRepository::class)->count(['username' => 'alice']));
    }

    /** A registration without history is deleted with its personal state (spam accounts, ADR 052). */
    public function testDeleteRemovesAnAccountWithoutHistoryAndItsPersonalState(): void
    {
        $spam = UserFactory::createOne(['username' => 'spam', 'email' => 'spam@example.test']);
        $connection = self::getContainer()->get(Connection::class);
        $connection->insert('data_table_preference', ['user_id' => $spam->getId(), 'table_key' => 'imports', 'configuration' => '{}', 'created_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-01 10:00:00']);

        self::assertSame([], $this->service()->history($spam));
        $this->service()->delete($spam);

        self::assertSame(0, self::getContainer()->get(UserRepository::class)->count(['username' => 'spam']));
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM data_table_preference'));
    }

    /**
     * ADR 052, section 7 (#2501): the hard delete erases the same personal values as the removal by pseudonymisation.
     * The registration entry, the cookie consent with its audit entry, two failed sign-ins (username and e-mail) and
     * one tracked request of the account exist before; afterwards no table keeps its username, e-mail or display name.
     */
    public function testDeleteLeavesNoPersonalValueOfTheAccount(): void
    {
        $spam = UserFactory::createOne(['username' => 'spammer', 'email' => 'victim@example.test', 'displayName' => 'Spam Sender']);
        $spamId = (int) $spam->getId();
        $container = self::getContainer();
        $connection = $container->get(Connection::class);
        $entityManager = $container->get(EntityManagerInterface::class);
        $entityManager->persist(new CookieConsent('consent-subject-1')->setUser($spam)->setConsents(true));
        $entityManager->flush();
        $recorder = $container->get(LoginFailureRecorder::class);
        foreach (['spammer', 'victim@example.test'] as $identifier) {
            $connection->insert('login_failure_event', ['occurred_at' => '2026-12-01 10:00:00', 'kind' => 'failure', 'identifier_hash' => $recorder->identifierHash($identifier), 'ip_hash' => 'ip-1']);
        }
        $connection->insert('analytics_request', [
            'occurred_at' => '2026-12-01 10:00:00', 'feature_area' => 'dashboard', 'http_status' => 200, 'is_authenticated' => true,
            'analytics_user_key' => $container->get(AnalyticsUserKeyGenerator::class)->generate($spamId), 'browser_family' => 'firefox', 'device_type' => 'desktop',
        ], ['is_authenticated' => ParameterType::BOOLEAN]);
        self::assertSame(1, (int) $connection->fetchOne("SELECT COUNT(*) FROM audit_log WHERE entity_class = :class AND action = 'create' AND changes::text LIKE '%victim@example.test%'", ['class' => User::class]));
        self::assertSame(1, (int) $connection->fetchOne("SELECT COUNT(*) FROM audit_log WHERE entity_class = :class AND changes::text LIKE '%consent-subject-1%'", ['class' => CookieConsent::class]));

        $this->service()->delete($spam);

        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM "user" WHERE id = :id', ['id' => $spamId]));
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM cookie_consent'));
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM login_failure_event'));
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM analytics_request'));
        $audit = (string) $connection->fetchOne("SELECT string_agg(changes::text || ' ' || COALESCE(metadata::text, ''), ' ') FROM audit_log");
        foreach (['spammer', 'victim@example.test', 'Spam Sender', 'consent-subject-1'] as $removed) {
            self::assertStringNotContainsString($removed, $audit);
        }

        // The entries stay; the deletion entry names the account by its id only.
        $deletion = json_decode((string) $connection->fetchOne("SELECT metadata FROM audit_log WHERE entity_class = :class AND action = 'delete'", ['class' => User::class]), true);
        self::assertSame(['intent' => 'user.cli.deleted', 'intent_metadata' => ['source' => 'cli', 'user_id' => $spamId]], $deletion);
        self::assertSame(1, (int) $connection->fetchOne("SELECT COUNT(*) FROM audit_log WHERE entity_class = :class AND entity_id = :id AND action = 'create'", ['class' => User::class, 'id' => (string) $spamId]));
    }

    /** A failing step rolls the whole delete back: the participants' changes are undone and the account stays. */
    public function testAFailingParticipantRollsTheDeleteBack(): void
    {
        $spam = UserFactory::createOne(['username' => 'spam', 'email' => 'spam@example.test']);
        $spamId = (int) $spam->getId();
        $connection = self::getContainer()->get(Connection::class);
        $connection->insert('data_table_preference', ['user_id' => $spamId, 'table_key' => 'imports', 'configuration' => '{}', 'created_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-01 10:00:00']);
        $failure = new \RuntimeException('participant failed');

        try {
            $this->serviceWithParticipants([
                $this->participant(static fn (RemovedAccount $account): int => $connection->executeStatement('DELETE FROM data_table_preference WHERE user_id = :user', ['user' => $account->id])),
                $this->participant(static fn (): never => throw $failure),
            ])->delete($spam);
            self::fail('Expected the failure of the participant.');
        } catch (\RuntimeException $exception) {
            self::assertSame($failure, $exception);
        }

        self::assertFalse($connection->isTransactionActive());
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM "user" WHERE id = :id', ['id' => $spamId]));
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM data_table_preference'));
        self::assertSame(0, (int) $connection->fetchOne("SELECT COUNT(*) FROM audit_log WHERE action = 'delete'"));
        self::assertNull(self::getContainer()->get(AuditContext::class)->getCurrentIntent());
    }

    /** A foreign key violation while deleting is reported as a referenced account, and nothing is changed. */
    public function testAForeignKeyViolationRefusesTheDelete(): void
    {
        $spam = UserFactory::createOne(['username' => 'spam', 'email' => 'spam@example.test']);
        $spamId = (int) $spam->getId();
        $connection = self::getContainer()->get(Connection::class);

        try {
            $this->serviceWithParticipants([
                // A row that refers to an account that does not exist violates the foreign key.
                $this->participant(static fn (): int => $connection->insert('data_table_preference', ['user_id' => -1, 'table_key' => 'imports', 'configuration' => '{}', 'created_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-01 10:00:00'])),
            ])->delete($spam);
            self::fail('Expected UserNotDeletableException.');
        } catch (UserNotDeletableException $exception) {
            self::assertSame(UserNotDeletableException::REFERENCED, $exception->getMessage());
        }

        self::assertFalse($connection->isTransactionActive());
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM "user" WHERE id = :id', ['id' => $spamId]));
        self::assertSame(0, (int) $connection->fetchOne("SELECT COUNT(*) FROM audit_log WHERE action = 'delete'"));
        self::assertNull(self::getContainer()->get(AuditContext::class)->getCurrentIntent());
    }

    private function promotionAuditEntries(): int
    {
        return (int) self::getContainer()->get(Connection::class)->fetchOne(
            "SELECT COUNT(*) FROM audit_log WHERE intent = 'user.cli.promoted_admin'",
        );
    }

    private function service(): AdministrativeUserService
    {
        /** @var AdministrativeUserService $service */
        $service = self::getContainer()->get(AdministrativeUserService::class);

        return $service;
    }

    private function serviceWithAlwaysAvailableIdentity(): DoctrineAdministrativeUserService
    {
        $container = self::getContainer();

        return new DoctrineAdministrativeUserService(
            $container->get(EntityManagerInterface::class),
            $container->get(UserRepository::class),
            $container->get(UserPasswordHasherInterface::class),
            $container->get(ValidatorInterface::class),
            new AlwaysAvailableRegistrationIdentityChecker($container->get(TranslatorInterface::class)),
            $container->get(AuditContext::class),
            $container->get(EventDispatcherInterface::class),
            $container->get(AccountHistoryQuery::class),
            [],
        );
    }

    /**
     * @param list<AccountRemovalParticipantInterface> $participants
     */
    private function serviceWithParticipants(array $participants): DoctrineAdministrativeUserService
    {
        $container = self::getContainer();

        return new DoctrineAdministrativeUserService(
            $container->get(EntityManagerInterface::class),
            $container->get(UserRepository::class),
            $container->get(UserPasswordHasherInterface::class),
            $container->get(ValidatorInterface::class),
            $container->get(RegistrationIdentityGuard::class),
            $container->get(AuditContext::class),
            $container->get(EventDispatcherInterface::class),
            $container->get(AccountHistoryQuery::class),
            $participants,
        );
    }

    /**
     * @param \Closure(RemovedAccount): int $step
     */
    private function participant(\Closure $step): AccountRemovalParticipantInterface
    {
        return new readonly class($step) implements AccountRemovalParticipantInterface {
            /** @param \Closure(RemovedAccount): int $step */
            public function __construct(private \Closure $step)
            {
            }

            public function key(): string
            {
                return 'test';
            }

            public function removeForAccount(RemovedAccount $account): array
            {
                return ['rows' => ($this->step)($account)];
            }
        };
    }
}
