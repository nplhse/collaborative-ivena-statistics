<?php

declare(strict_types=1);

namespace App\Import\Infrastructure\AccountRemoval;

use App\Shared\Application\AccountRemoval\AccountRemovalParticipantInterface;
use App\Shared\Application\AccountRemoval\RemovedAccount;
use Doctrine\DBAL\Connection;

/**
 * Import part of the account removal (ADR 052): the account's import milestones are deleted. Imports and runs keep the account as their pseudonymous reference.
 *
 * @psalm-suppress UnusedClass Tagged via AccountRemovalParticipantInterface.
 */
final readonly class ImportAccountRemovalParticipant implements AccountRemovalParticipantInterface
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    #[\Override]
    public function key(): string
    {
        return 'import';
    }

    #[\Override]
    public function removeForAccount(RemovedAccount $account): array
    {
        return [
            'milestones' => (int) $this->connection->executeStatement('DELETE FROM user_import_milestone WHERE user_id = :user', ['user' => $account->id]),
        ];
    }
}
