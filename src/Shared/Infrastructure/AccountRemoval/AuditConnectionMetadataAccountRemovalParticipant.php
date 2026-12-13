<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\AccountRemoval;

use App\Shared\Application\AccountRemoval\AccountRemovalParticipantInterface;
use App\Shared\Application\AccountRemoval\RemovedAccount;
use App\Shared\Infrastructure\Audit\AuditPersonalValueEraser;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * Removes IP address and user agent from every audit entry the account caused (ADR 052, sections 1 and 8).
 *
 * Runs after every other participant, Research included, because a participant can write audit entries of its own
 * with the account as actor (the research withdrawal does); those are covered too. It is a single update of the audit
 * log, so it adds little risk after the withdrawal has removed export archives.
 *
 * @psalm-suppress UnusedClass Tagged via AccountRemovalParticipantInterface.
 */
#[AsTaggedItem(priority: -1000)]
final readonly class AuditConnectionMetadataAccountRemovalParticipant implements AccountRemovalParticipantInterface
{
    public function __construct(
        private AuditPersonalValueEraser $auditEraser,
    ) {
    }

    #[\Override]
    public function key(): string
    {
        return 'audit';
    }

    #[\Override]
    public function removeForAccount(RemovedAccount $account): array
    {
        return ['connection_metadata' => $this->auditEraser->eraseConnectionMetadataOfActor($account->id)];
    }
}
