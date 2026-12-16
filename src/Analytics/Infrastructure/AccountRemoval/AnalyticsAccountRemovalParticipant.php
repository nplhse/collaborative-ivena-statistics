<?php

declare(strict_types=1);

namespace App\Analytics\Infrastructure\AccountRemoval;

use App\Analytics\Application\RequestTracking\AnalyticsUserKeyGenerator;
use App\Shared\Application\AccountRemoval\AccountRemovalParticipantInterface;
use App\Shared\Application\AccountRemoval\RemovedAccount;
use Doctrine\DBAL\Connection;

/**
 * Analytics part of the account removal (ADR 052): the raw request rows with the account's analytics key are deleted.
 * The daily aggregates hold no key and stay.
 *
 * @psalm-suppress UnusedClass Tagged via AccountRemovalParticipantInterface.
 */
final readonly class AnalyticsAccountRemovalParticipant implements AccountRemovalParticipantInterface
{
    public function __construct(
        private Connection $connection,
        private AnalyticsUserKeyGenerator $keyGenerator,
    ) {
    }

    #[\Override]
    public function key(): string
    {
        return 'analytics';
    }

    #[\Override]
    public function removeForAccount(RemovedAccount $account): array
    {
        return [
            'requests' => (int) $this->connection->executeStatement(
                'DELETE FROM analytics_request WHERE analytics_user_key = :key',
                ['key' => $this->keyGenerator->generate($account->id)],
            ),
        ];
    }
}
