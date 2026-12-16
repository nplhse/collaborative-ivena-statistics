<?php

declare(strict_types=1);

namespace App\Allocation\Infrastructure\AccountRemoval;

use App\Allocation\Domain\Entity\HospitalAssignmentRequest;
use App\Allocation\Domain\Enum\HospitalAssignmentRequestStatus;
use App\Shared\Application\AccountRemoval\AccountRemovalParticipantInterface;
use App\Shared\Application\AccountRemoval\RemovedAccount;
use App\Shared\Infrastructure\Audit\AuditPersonalValueEraser;
use Doctrine\DBAL\Connection;

/**
 * Allocation part of the account removal (ADR 052): the account's hospital grants and its pending hospital assignment
 * requests are deleted, and the audit entries of the deleted requests lose their changes (hospital name, explanation,
 * comment). Decided requests stay with the account as their pseudonymous requester; the audit log keeps the grants.
 *
 * @psalm-suppress UnusedClass Tagged via AccountRemovalParticipantInterface.
 */
final readonly class AllocationAccountRemovalParticipant implements AccountRemovalParticipantInterface
{
    public function __construct(
        private Connection $connection,
        private AuditPersonalValueEraser $auditEraser,
    ) {
    }

    #[\Override]
    public function key(): string
    {
        return 'allocation';
    }

    #[\Override]
    public function removeForAccount(RemovedAccount $account): array
    {
        $pending = ['user' => $account->id, 'pending' => HospitalAssignmentRequestStatus::Pending->value];
        /** @var list<int|string> $pendingRequestIds */
        $pendingRequestIds = $this->connection->fetchFirstColumn(
            'SELECT id FROM hospital_assignment_request WHERE requester_id = :user AND status = :pending',
            $pending,
        );

        $removed = [
            'access_grants' => (int) $this->connection->executeStatement('DELETE FROM hospital_access_grant WHERE user_id = :user', ['user' => $account->id]),
            'pending_assignment_requests' => (int) $this->connection->executeStatement(
                'DELETE FROM hospital_assignment_request WHERE requester_id = :user AND status = :pending',
                $pending,
            ),
        ];
        $this->auditEraser->clearChangesOfEntities(HospitalAssignmentRequest::class, $pendingRequestIds);

        return $removed;
    }
}
