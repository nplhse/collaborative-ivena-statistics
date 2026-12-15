<?php

declare(strict_types=1);

namespace App\Statistics\Infrastructure\AccountRemoval;

use App\Shared\Application\AccountRemoval\AccountRemovalParticipantInterface;
use App\Shared\Application\AccountRemoval\RemovedAccount;
use Doctrine\DBAL\Connection;

/**
 * Statistics part of the account removal (ADR 052): every saved explorer view the account created, private or shared, is deleted with its favourites, and so are the account's favourites of other views.
 *
 * @psalm-suppress UnusedClass Tagged via AccountRemovalParticipantInterface.
 */
final readonly class StatisticsAccountRemovalParticipant implements AccountRemovalParticipantInterface
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    #[\Override]
    public function key(): string
    {
        return 'statistics';
    }

    #[\Override]
    public function removeForAccount(RemovedAccount $account): array
    {
        return [
            'saved_view_favorites' => (int) $this->connection->executeStatement('DELETE FROM saved_explorer_view_favorite WHERE user_id = :user', ['user' => $account->id]),
            'saved_views' => (int) $this->connection->executeStatement('DELETE FROM saved_explorer_view WHERE created_by_id = :user', ['user' => $account->id]),
        ];
    }
}
