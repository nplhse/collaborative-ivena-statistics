<?php

declare(strict_types=1);

namespace App\Encounter\Infrastructure\AccountRemoval;

use App\Shared\Application\AccountRemoval\AccountRemovalParticipantInterface;
use App\Shared\Application\AccountRemoval\RemovedAccount;
use Doctrine\DBAL\Connection;

/**
 * Encounter part of the account removal (ADR 052): the account's encounter grants are deleted (the audit log keeps them). Decisions keep the account as their pseudonymous reference.
 *
 * @psalm-suppress UnusedClass Tagged via AccountRemovalParticipantInterface.
 */
final readonly class EncounterAccountRemovalParticipant implements AccountRemovalParticipantInterface
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    #[\Override]
    public function key(): string
    {
        return 'encounter';
    }

    #[\Override]
    public function removeForAccount(RemovedAccount $account): array
    {
        return [
            'access_grants' => (int) $this->connection->executeStatement('DELETE FROM encounter_access_grant WHERE user_id = :user', ['user' => $account->id]),
        ];
    }
}
