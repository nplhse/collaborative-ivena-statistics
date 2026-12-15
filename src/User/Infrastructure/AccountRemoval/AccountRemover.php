<?php

declare(strict_types=1);

namespace App\User\Infrastructure\AccountRemoval;

use App\Shared\Application\AccountRemoval\AccountRemovalAfterCommitInterface;
use App\Shared\Application\AccountRemoval\AccountRemovalParticipantInterface;
use App\Shared\Application\AccountRemoval\RemovedAccount;
use App\Shared\Infrastructure\Audit\AuditContext;
use App\Shared\Infrastructure\Audit\Entity\AuditEntry;
use App\User\Application\AccountRemoval\AccountRemovalFailedException;
use App\User\Application\AccountRemoval\AccountRemovalRefusedException;
use App\User\Application\AccountRemoval\AccountRemovalTrigger;
use App\User\Domain\Entity\User;
use App\User\Domain\Security\UserRole;
use App\User\Infrastructure\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Removes an account by pseudonymisation in place (ADR 052): every participant removes or clears its context's data
 * of the account, then the account row loses its personal values and is marked as removed. All of it runs in one
 * transaction; the removal is recorded in one audit entry (`user.account_removed`) that holds no removed value.
 *
 * The field-level audit of the account row is suppressed while it is pseudonymised, because it would store the old
 * username and e-mail address again as `old` values.
 */
final readonly class AccountRemover
{
    /**
     * Version of the removal routine, stored in the audit entry. Raise it whenever a participant or the personal data
     * inventory (docs/04-features/user/personal-data-inventory.md) changes what the removal does.
     */
    public const int ROUTINE_VERSION = 2;

    /** Step name of the account row itself in the audit entry. */
    public const string ACCOUNT_STEP = 'account';

    /**
     * @param iterable<AccountRemovalParticipantInterface> $participants
     *
     * @psalm-suppress PossiblyUnusedMethod Wired by the container.
     */
    public function __construct(
        private ManagerRegistry $registry,
        private EntityManagerInterface $entityManager,
        private UserRepository $users,
        private AuditContext $auditContext,
        private UserPasswordHasherInterface $passwordHasher,
        private ClockInterface $clock,
        #[AutowireIterator(AccountRemovalParticipantInterface::TAG)]
        private iterable $participants,
    ) {
    }

    /**
     * Refuses when the account must not be removed now; the account and everything else stay unchanged.
     *
     * @throws AccountRemovalRefusedException
     */
    public function assertRemovable(User $user): void
    {
        if (!$user->getHospitals()->isEmpty()) {
            throw AccountRemovalRefusedException::hospitalOwner();
        }

        if (\in_array(UserRole::ADMIN, $user->getRoles(), true) && !$this->users->hasOtherActiveAdministrator($user)) {
            throw AccountRemovalRefusedException::lastAdministrator();
        }
    }

    /**
     * Removes the account. An account that is already removed stays as it is and nothing is recorded again. The rows
     * per step are recorded in the audit entry.
     *
     * @param User|null $actor the administrator for AccountRemovalTrigger::Admin; the account itself for a self-removal
     *
     * @throws AccountRemovalRefusedException
     * @throws AccountRemovalFailedException  the removal was rolled back and the failed attempt recorded
     */
    public function remove(User $user, AccountRemovalTrigger $trigger, ?User $actor): void
    {
        if ($user->isDeleted()) {
            return;
        }

        $this->assertRemovable($user);

        $userId = $user->getId() ?? throw new \LogicException('Only a stored account can be removed.');
        $account = new RemovedAccount($userId, (string) $user->getUsername(), (string) $user->getEmail());
        $actorId = AccountRemovalTrigger::Self === $trigger ? $userId : $actor?->getId();
        $connection = $this->entityManager->getConnection();
        $steps = [];
        $step = null;

        $connection->beginTransaction();
        try {
            foreach ($this->participants as $participant) {
                $step = $participant->key();
                $steps[$step] = $participant->removeForAccount($account);
            }

            $step = self::ACCOUNT_STEP;
            $now = $this->clock->now();
            $user->pseudonymise($this->passwordHasher->hashPassword($user, bin2hex(random_bytes(32))), $now);
            $steps[$step] = ['users' => 1];

            $this->auditContext->pushSuppressedEntityAudit([User::class]);
            try {
                $this->entityManager->persist($this->auditEntry($this->entityManager, $userId, $trigger, $actorId, $steps, null));
                $this->entityManager->flush();
            } finally {
                $this->auditContext->popSuppressedEntityAudit();
            }

            $connection->commit();
        } catch (\Throwable $exception) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }

            $this->eachAfterCommit(static fn (AccountRemovalAfterCommitInterface $participant) => $participant->discard());

            $this->recordFailure($userId, $trigger, $actorId, $step ?? self::ACCOUNT_STEP);

            throw new AccountRemovalFailedException($step ?? self::ACCOUNT_STEP, $exception);
        }

        // Only now, so a rollback never leaves the database pointing at files that are already gone (#2504).
        $this->eachAfterCommit(static fn (AccountRemovalAfterCommitInterface $participant) => $participant->afterCommit());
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

    /**
     * The failed attempt is recorded after the rollback, with a fresh entity manager when the failure closed it.
     */
    private function recordFailure(int $userId, AccountRemovalTrigger $trigger, ?int $actorId, string $failedStep): void
    {
        $entityManager = $this->entityManager->isOpen() ? $this->entityManager : $this->registry->resetManager();
        if (!$entityManager instanceof EntityManagerInterface) {
            return;
        }

        $entityManager->clear();
        $this->auditContext->pushSuppressedEntityAudit([User::class]);
        try {
            $entityManager->persist($this->auditEntry($entityManager, $userId, $trigger, $actorId, [], $failedStep));
            $entityManager->flush();
        } finally {
            $this->auditContext->popSuppressedEntityAudit();
        }
    }

    /**
     * @param array<string, array<string, int>> $steps
     */
    private function auditEntry(
        EntityManagerInterface $entityManager,
        int $userId,
        AccountRemovalTrigger $trigger,
        ?int $actorId,
        array $steps,
        ?string $failedStep,
    ): AuditEntry {
        $intentMetadata = [
            'trigger' => $trigger->value,
            'routine_version' => self::ROUTINE_VERSION,
            'outcome' => null === $failedStep ? AuditEntry::OUTCOME_SUCCESS : AuditEntry::OUTCOME_FAILED,
        ];
        if (null !== $failedStep) {
            $intentMetadata['failed_step'] = $failedStep;
        } else {
            $intentMetadata['steps'] = $steps;
        }

        // A self-removal stores no IP address or user agent of the person it removes (ADR 052, section 5).
        $requestMetadata = AccountRemovalTrigger::Admin === $trigger ? $this->auditContext->requestMetadata() : [];

        return new AuditEntry(
            $this->clock->now(),
            $this->auditContext->ensureRequestId(static fn (): string => Uuid::v7()->toRfc4122()),
            null !== $actorId ? $entityManager->getReference(User::class, $actorId) : null,
            $this->auditContext->getOrigin() ?? AuditContext::ORIGIN_CLI,
            'update',
            User::class,
            (string) $userId,
            null === $failedStep ? ['deletedAt' => ['old' => null, 'new' => $this->clock->now()->format(\DATE_ATOM)]] : [],
            [
                'intent' => AuditEntry::INTENT_USER_ACCOUNT_REMOVED,
                'intent_metadata' => $intentMetadata,
                ...$requestMetadata,
            ],
            AccountRemovalTrigger::Admin === $trigger ? $this->auditContext->getSessionRef() : null,
        );
    }
}
