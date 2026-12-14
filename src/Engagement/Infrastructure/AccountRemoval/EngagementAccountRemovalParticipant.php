<?php

declare(strict_types=1);

namespace App\Engagement\Infrastructure\AccountRemoval;

use App\Engagement\Domain\Entity\MonthlyReminderDispatch;
use App\Shared\Application\AccountRemoval\AccountRemovalParticipantInterface;
use App\Shared\Application\AccountRemoval\RemovedAccount;
use App\Shared\Infrastructure\Audit\AuditPersonalValueEraser;

/**
 * Engagement part of the account removal (ADR 052): audit entries of reminder dispatches written before the dispatches
 * kept the account id lose the copy of the account's e-mail address. The dispatches themselves keep the pseudonymous
 * account id (section 10).
 *
 * @psalm-suppress UnusedClass Tagged via AccountRemovalParticipantInterface.
 */
final readonly class EngagementAccountRemovalParticipant implements AccountRemovalParticipantInterface
{
    public function __construct(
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
            'reminder_audit_entries' => $this->auditEraser->eraseFieldValue(MonthlyReminderDispatch::class, 'recipientEmail', $account->email),
        ];
    }
}
