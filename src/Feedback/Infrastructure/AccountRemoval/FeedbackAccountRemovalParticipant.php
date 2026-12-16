<?php

declare(strict_types=1);

namespace App\Feedback\Infrastructure\AccountRemoval;

use App\Shared\Application\AccountRemoval\AccountRemovalParticipantInterface;
use App\Shared\Application\AccountRemoval\RemovedAccount;
use Doctrine\DBAL\Connection;

/**
 * Feedback part of the account removal (ADR 052): the user agent and any e-mail address stored with the account's feedback are cleared; the message stays (section 6).
 *
 * @psalm-suppress UnusedClass Tagged via AccountRemovalParticipantInterface.
 */
final readonly class FeedbackAccountRemovalParticipant implements AccountRemovalParticipantInterface
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    #[\Override]
    public function key(): string
    {
        return 'feedback';
    }

    #[\Override]
    public function removeForAccount(RemovedAccount $account): array
    {
        return [
            'feedback' => (int) $this->connection->executeStatement(
                'UPDATE feedback SET user_agent = NULL, guest_email = NULL WHERE submitted_by_id = :user AND (user_agent IS NOT NULL OR guest_email IS NOT NULL)',
                ['user' => $account->id],
            ),
        ];
    }
}
