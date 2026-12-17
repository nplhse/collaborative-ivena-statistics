<?php

declare(strict_types=1);

namespace App\User\Infrastructure\AccountRemoval;

use App\Shared\Application\AccountRemoval\AccountRemovalParticipantInterface;
use App\Shared\Application\AccountRemoval\RemovedAccount;
use App\Shared\Infrastructure\Audit\AuditPersonalValueEraser;
use App\User\Domain\Entity\User;
use App\User\Domain\Enum\TermsAcceptanceKind;
use App\User\Infrastructure\Security\LoginFailure\LoginFailureRecorder;
use Doctrine\DBAL\Connection;

/**
 * User part of the account removal (ADR 052): password reset requests, the activity projection, the acceptances of
 * the terms of use (the upload authority stays) and the failed sign-ins with the old username or e-mail are deleted;
 * the personal fields leave the audit entries about the account, and its username the impersonation entries.
 *
 * @psalm-suppress UnusedClass Tagged via AccountRemovalParticipantInterface.
 */
final readonly class UserAccountRemovalParticipant implements AccountRemovalParticipantInterface
{
    /** Fields of `User` whose values are personal in the audit `changes`; password and two-factor are masked already. */
    public const array AUDITED_PERSONAL_FIELDS = ['username', 'email', 'pendingEmail', 'displayName', 'locale'];

    /** Usernames that impersonation entries copy into their metadata (`SwitchUserSubscriber`). */
    public const array IMPERSONATION_METADATA_KEYS = ['impersonatorUsername', 'targetUsername'];

    public function __construct(
        private Connection $connection,
        private AuditPersonalValueEraser $auditEraser,
        private LoginFailureRecorder $loginFailureRecorder,
    ) {
    }

    #[\Override]
    public function key(): string
    {
        return 'user';
    }

    #[\Override]
    public function removeForAccount(RemovedAccount $account): array
    {
        $identifierHashes = array_values(array_filter([
            $this->loginFailureRecorder->identifierHash($account->username),
            $this->loginFailureRecorder->identifierHash($account->email),
        ]));

        return [
            'reset_password_requests' => (int) $this->connection->executeStatement('DELETE FROM reset_password_request WHERE user_id = :user', ['user' => $account->id]),
            'activities' => (int) $this->connection->executeStatement('DELETE FROM user_activity WHERE user_id = :user', ['user' => $account->id]),
            'terms_acceptances' => (int) $this->connection->executeStatement(
                'DELETE FROM terms_acceptance WHERE user_id = :user AND kind = :kind',
                ['user' => $account->id, 'kind' => TermsAcceptanceKind::Terms->value],
            ),
            'login_failures' => array_sum(array_map(
                fn (string $hash): int => (int) $this->connection->executeStatement('DELETE FROM login_failure_event WHERE identifier_hash = :hash', ['hash' => $hash]),
                $identifierHashes,
            )),
            'audit_entries' => $this->auditEraser->eraseFieldsOfEntities(User::class, [(string) $account->id], self::AUDITED_PERSONAL_FIELDS),
            'impersonation_audit_entries' => $this->auditEraser->eraseMetadataValue(self::IMPERSONATION_METADATA_KEYS, $account->username),
        ];
    }
}
