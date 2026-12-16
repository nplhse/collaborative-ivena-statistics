<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\AccountRemoval;

use App\Shared\Application\AccountRemoval\AccountRemovalParticipantInterface;
use App\Shared\Application\AccountRemoval\RemovedAccount;
use App\Shared\Domain\Entity\CookieConsent;
use App\Shared\Infrastructure\Audit\AuditPersonalValueEraser;
use Doctrine\DBAL\Connection;

/**
 * Shared part of the account removal (ADR 052): table preferences and cookie consents are deleted, and the consent
 * values leave the audit entries of its consents. IP address and user agent of the account's audit entries are erased
 * by `AuditConnectionMetadataAccountRemovalParticipant`, which runs after all others.
 *
 * @psalm-suppress UnusedClass Tagged via AccountRemovalParticipantInterface.
 */
final readonly class SharedAccountRemovalParticipant implements AccountRemovalParticipantInterface
{
    public function __construct(
        private Connection $connection,
        private AuditPersonalValueEraser $auditEraser,
    ) {
    }

    #[\Override]
    public function key(): string
    {
        return 'shared';
    }

    #[\Override]
    public function removeForAccount(RemovedAccount $account): array
    {
        /** @var list<int|string> $consentIds */
        $consentIds = $this->connection->fetchFirstColumn('SELECT id FROM cookie_consent WHERE user_id = :user', ['user' => $account->id]);
        $consentAuditEntries = $this->auditEraser->eraseFieldsOfEntities(
            CookieConsent::class,
            array_map(strval(...), $consentIds),
            ['subjectId', 'preferences'],
        );

        return [
            'data_table_preferences' => (int) $this->connection->executeStatement('DELETE FROM data_table_preference WHERE user_id = :user', ['user' => $account->id]),
            'cookie_consents' => (int) $this->connection->executeStatement('DELETE FROM cookie_consent WHERE user_id = :user', ['user' => $account->id]),
            'cookie_consent_audit_entries' => $consentAuditEntries,
        ];
    }
}
