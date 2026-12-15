<?php

declare(strict_types=1);

namespace App\Content\Infrastructure\AccountRemoval;

use App\Shared\Application\AccountRemoval\AccountRemovalParticipantInterface;
use App\Shared\Application\AccountRemoval\RemovedAccount;
use Doctrine\DBAL\Connection;

/**
 * Content part of the account removal (ADR 052): reactions and help votes are deleted. Posts and comments stay with the account as their pseudonymous author (section 6).
 *
 * @psalm-suppress UnusedClass Tagged via AccountRemovalParticipantInterface.
 */
final readonly class ContentAccountRemovalParticipant implements AccountRemovalParticipantInterface
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    #[\Override]
    public function key(): string
    {
        return 'content';
    }

    #[\Override]
    public function removeForAccount(RemovedAccount $account): array
    {
        return [
            'reactions' => (int) $this->connection->executeStatement('DELETE FROM reaction WHERE user_id = :user', ['user' => $account->id]),
            'help_votes' => (int) $this->connection->executeStatement('DELETE FROM help_feedback WHERE user_id = :user', ['user' => $account->id]),
        ];
    }
}
