<?php

declare(strict_types=1);

namespace App\User\Infrastructure\AdministrativeUser;

use App\Shared\Application\AccountRemoval\AccountRemovalAfterCommitInterface;
use App\Shared\Application\AccountRemoval\AccountRemovalParticipantInterface;
use App\Shared\Application\AccountRemoval\RemovedAccount;
use App\Shared\Infrastructure\Audit\AuditContext;
use App\User\Application\AdministrativeUser\AdministrativeUserService;
use App\User\Application\AdministrativeUser\AdministrativeUserValidationException;
use App\User\Application\AdministrativeUser\CreateUserInput;
use App\User\Application\AdministrativeUser\IdentityTakenException;
use App\User\Application\AdministrativeUser\LastAdministratorException;
use App\User\Application\AdministrativeUser\UserNotDeletableException;
use App\User\Application\Event\UserRegistered;
use App\User\Domain\Entity\User;
use App\User\Domain\Security\UserRole;
use App\User\Domain\Validator\UserPasswordConstraints;
use App\User\Domain\Validator\UserUsernameConstraints;
use App\User\Infrastructure\Query\AccountHistoryQuery;
use App\User\Infrastructure\Registration\RegistrationIdentityGuard;
use App\User\Infrastructure\Repository\UserRepository;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Validator\Constraints\Email;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\ConstraintViolationListInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/** @psalm-suppress UnusedClass Wired via #[AsAlias] for AdministrativeUserService. */
#[AsAlias(AdministrativeUserService::class)]
final readonly class DoctrineAdministrativeUserService implements AdministrativeUserService
{
    /**
     * @param iterable<AccountRemovalParticipantInterface> $participants
     */
    public function __construct(
        private EntityManagerInterface $entityManager,
        private UserRepository $userRepository,
        private UserPasswordHasherInterface $passwordHasher,
        private ValidatorInterface $validator,
        private RegistrationIdentityGuard $registrationIdentityGuard,
        private AuditContext $auditContext,
        private EventDispatcherInterface $eventDispatcher,
        private AccountHistoryQuery $accountHistory,
        #[AutowireIterator(AccountRemovalParticipantInterface::TAG)]
        private iterable $participants,
    ) {
    }

    #[\Override]
    public function create(CreateUserInput $input): User
    {
        $user = new User()
            ->setUsername($input->username)
            ->setEmail($input->email)
            ->setIsVerified(true)
            ->setIsEnabled(true)
            ->setCredentialsExpired(false);

        $username = $user->getUsername() ?? '';
        $email = $user->getEmail() ?? '';

        $violations = [
            ...$this->messages($this->validator->validate($username, UserUsernameConstraints::forUsername())),
            ...$this->messages($this->validator->validate($email, [new NotBlank(), new Email()])),
            ...$this->messages($this->validator->validate($input->plainPassword, UserPasswordConstraints::forPlainPassword())),
        ];
        if ([] !== $violations) {
            throw new AdministrativeUserValidationException($violations);
        }

        if ($this->isIdentityTaken($username, $email)) {
            throw new IdentityTakenException();
        }

        $roles = [];
        if ($input->grantAdmin) {
            $roles[] = UserRole::ADMIN;
        }
        $user->setRoles($roles);
        $user->setPassword($this->passwordHasher->hashPassword($user, $input->plainPassword));

        $this->entityManager->persist($user);
        $this->auditContext->beginIntent('user.cli.created', ['source' => 'cli']);
        try {
            $this->entityManager->flush();
        } catch (UniqueConstraintViolationException) {
            $this->entityManager->clear();

            throw new IdentityTakenException();
        } finally {
            $this->auditContext->endIntent();
        }

        $userId = $user->getId();
        if (null === $userId) {
            throw new \LogicException('Persisted user has no id.');
        }

        $this->eventDispatcher->dispatch(new UserRegistered($userId));

        return $user;
    }

    #[\Override]
    public function isIdentityTaken(string $username, string $email): bool
    {
        return $this->registrationIdentityGuard->isIdentityTaken($username, $email);
    }

    #[\Override]
    public function findById(int $id): ?User
    {
        $user = $this->userRepository->find($id);

        return $user instanceof User ? $user : null;
    }

    #[\Override]
    public function hasOtherActiveAdministrator(User $user): bool
    {
        return $this->userRepository->hasOtherActiveAdministrator($user);
    }

    #[\Override]
    public function promoteToAdmin(User $user): void
    {
        if ($this->hasAdminRole($user)) {
            return;
        }

        $roles = $user->getRoles();
        $roles[] = UserRole::ADMIN;
        $user->setRoles(array_values(array_unique($roles)));

        $this->auditContext->beginIntent('user.cli.promoted_admin', ['source' => 'cli']);
        try {
            $this->entityManager->flush();
        } finally {
            $this->auditContext->endIntent();
        }
    }

    #[\Override]
    public function demoteFromAdmin(User $user): void
    {
        if (!$this->hasAdminRole($user)) {
            return;
        }

        if (!$this->hasOtherActiveAdministrator($user)) {
            throw new LastAdministratorException();
        }

        $roles = array_values(array_filter(
            $user->getRoles(),
            static fn (string $role): bool => UserRole::ADMIN !== $role,
        ));
        $user->setRoles($roles);

        $this->auditContext->beginIntent('user.cli.demoted_admin', ['source' => 'cli']);
        try {
            $this->entityManager->flush();
        } finally {
            $this->auditContext->endIntent();
        }
    }

    #[\Override]
    public function history(User $user): array
    {
        return $this->accountHistory->references((int) $user->getId());
    }

    #[\Override]
    public function delete(User $user): void
    {
        if ($this->hasAdminRole($user) && !$this->hasOtherActiveAdministrator($user)) {
            throw UserNotDeletableException::lastAdministrator();
        }

        if (!$user->getHospitals()->isEmpty()) {
            throw UserNotDeletableException::ownsHospitals();
        }

        // Only accounts without history are deleted; all others are pseudonymised (ADR 052, section 7).
        $references = $this->history($user);
        if ([] !== $references) {
            throw UserNotDeletableException::hasHistory($references);
        }

        $userId = $user->getId() ?? throw new \LogicException('Only a stored account can be deleted.');
        $account = new RemovedAccount($userId, (string) $user->getUsername(), (string) $user->getEmail());
        $viaCli = AuditContext::ORIGIN_CLI === ($this->auditContext->getOrigin() ?? AuditContext::ORIGIN_CLI);
        $connection = $this->entityManager->getConnection();

        // The deletion entry names the account by its id only; it must not copy a personal value (ADR 052, section 7).
        $this->auditContext->beginIntent(
            $viaCli ? 'user.cli.deleted' : 'user.admin.deleted',
            ['source' => $viaCli ? 'cli' : 'easyadmin', 'user_id' => $userId],
        );
        $connection->beginTransaction();
        try {
            // The same participants as the account removal clear what the other contexts keep about the account,
            // including its personal values in the audit log, which outlives the account row (ADR 052, section 7).
            foreach ($this->participants as $participant) {
                $participant->removeForAccount($account);
            }

            $this->entityManager->remove($user);
            $this->entityManager->flush();
            $connection->commit();
        } catch (ForeignKeyConstraintViolationException) {
            $this->rollBack();

            throw UserNotDeletableException::referenced();
        } catch (\Throwable $exception) {
            $this->rollBack();

            throw $exception;
        } finally {
            $this->auditContext->endIntent();
        }

        // Only now, so a rollback never leaves the database pointing at files that are already gone (#2504).
        $this->eachAfterCommit(static fn (AccountRemovalAfterCommitInterface $participant) => $participant->afterCommit());
    }

    private function rollBack(): void
    {
        $connection = $this->entityManager->getConnection();
        if ($connection->isTransactionActive()) {
            $connection->rollBack();
        }

        $this->entityManager->clear();
        $this->eachAfterCommit(static fn (AccountRemovalAfterCommitInterface $participant) => $participant->discard());
    }

    /**
     * @param \Closure(AccountRemovalAfterCommitInterface): void $call
     */
    private function eachAfterCommit(\Closure $call): void
    {
        foreach ($this->participants as $participant) {
            if ($participant instanceof AccountRemovalAfterCommitInterface) {
                $call($participant);
            }
        }
    }

    private function hasAdminRole(User $user): bool
    {
        return \in_array(UserRole::ADMIN, $user->getRoles(), true);
    }

    /**
     * @return list<string>
     */
    private function messages(ConstraintViolationListInterface $violations): array
    {
        $messages = [];
        foreach ($violations as $violation) {
            $messages[] = (string) $violation->getMessage();
        }

        return $messages;
    }
}
