<?php

declare(strict_types=1);

namespace App\Notification\Infrastructure\AccountRemoval;

use App\Shared\Application\AccountRemoval\AccountRemovalParticipantInterface;
use App\Shared\Application\AccountRemoval\RemovedAccount;
use Doctrine\DBAL\Connection;

/**
 * Notification part of the account removal (ADR 052): the account's inbox, its state and preferences are deleted, and other people's notifications lose the account's stored username.
 *
 * @psalm-suppress UnusedClass Tagged via AccountRemovalParticipantInterface.
 */
final readonly class NotificationAccountRemovalParticipant implements AccountRemovalParticipantInterface
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    #[\Override]
    public function key(): string
    {
        return 'notification';
    }

    #[\Override]
    public function removeForAccount(RemovedAccount $account): array
    {
        $ownDeduplications = (int) $this->connection->executeStatement('DELETE FROM notification_deduplication WHERE recipient_id = :user', ['user' => $account->id]);

        return [
            'deduplications' => $ownDeduplications,
            'notifications' => (int) $this->connection->executeStatement('DELETE FROM notification WHERE recipient_id = :user', ['user' => $account->id]),
            'recipient_states' => (int) $this->connection->executeStatement('DELETE FROM notification_recipient_state WHERE user_id = :user', ['user' => $account->id]),
            'preferences' => (int) $this->connection->executeStatement('DELETE FROM user_notification_preference WHERE user_id = :user', ['user' => $account->id]),
            // Emptied until notifications reference the account and show "Deleted user" (ADR 052, section 10).
            'usernames_in_other_notifications' => (int) $this->connection->executeStatement(
                "UPDATE notification SET parameters = jsonb_set(parameters::jsonb, '{username}', '\"\"'::jsonb)::json WHERE (parameters::jsonb) ->> 'username' = :username",
                ['username' => $account->username],
            ),
        ];
    }
}
