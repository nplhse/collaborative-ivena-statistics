<?php

declare(strict_types=1);

namespace App\Engagement\Infrastructure\AccountRemoval;

use App\Engagement\Domain\Entity\MonthlyReminderDispatch;
use App\Shared\Application\AccountRemoval\AccountRemovalParticipantInterface;
use App\Shared\Application\AccountRemoval\RemovedAccount;
use App\Shared\Infrastructure\Audit\AuditPersonalValueEraser;
use Doctrine\DBAL\Connection;

/**
 * Engagement part of the account removal (ADR 052): reminder dispatches and their audit entries lose the copy of the
 * account's e-mail address; hospital, period and status stay.
 *
 * @psalm-suppress UnusedClass Tagged via AccountRemovalParticipantInterface.
 */
final readonly class EngagementAccountRemovalParticipant implements AccountRemovalParticipantInterface
{
    public function __construct(
        private Connection $connection,
        private AuditPersonalValueEraser $auditEraser,
    ) {
    }

    #[\Override]
    public function key(): string
    {
        return 'engagement';
    }

    #[\Override]
    public function removeForAccount(RemovedAccount $account): array
    {
        return [
            'reminder_dispatches' => $this->connection->executeStatement(
                "UPDATE monthly_reminder_dispatch SET recipient_email = '' WHERE LOWER(recipient_email) = LOWER(:email)",
                ['email' => $account->email],
            ),
            'reminder_audit_entries' => $this->auditEraser->eraseFieldValue(MonthlyReminderDispatch::class, 'recipientEmail', $account->email),
        ];
    }
}
