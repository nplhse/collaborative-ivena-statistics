<?php

declare(strict_types=1);

namespace App\Onboarding\Infrastructure\AccountRemoval;

use App\Shared\Application\AccountRemoval\AccountRemovalParticipantInterface;
use App\Shared\Application\AccountRemoval\RemovedAccount;
use Doctrine\DBAL\Connection;

/**
 * Onboarding part of the account removal (ADR 052): onboarding progress, dismissed release notes and opened items of
 * the "What's new for you" card (#2476) are deleted.
 *
 * @psalm-suppress UnusedClass Tagged via AccountRemovalParticipantInterface.
 */
final readonly class OnboardingAccountRemovalParticipant implements AccountRemovalParticipantInterface
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    #[\Override]
    public function key(): string
    {
        return 'onboarding';
    }

    #[\Override]
    public function removeForAccount(RemovedAccount $account): array
    {
        return [
            'onboarding_steps' => (int) $this->connection->executeStatement('DELETE FROM user_onboarding_step WHERE user_id = :user', ['user' => $account->id]),
            'whats_new_dismissals' => (int) $this->connection->executeStatement('DELETE FROM user_whats_new_dismissal WHERE user_id = :user', ['user' => $account->id]),
            'whats_new_item_clicks' => (int) $this->connection->executeStatement('DELETE FROM user_whats_new_item_click WHERE user_id = :user', ['user' => $account->id]),
        ];
    }
}
