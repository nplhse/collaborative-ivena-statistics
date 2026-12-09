<?php

declare(strict_types=1);

namespace App\Allocation\Infrastructure\AccountRemoval;

use App\Allocation\Domain\Enum\HospitalAssignmentRequestStatus;
use App\Shared\Application\AccountRemoval\AccountRemovalParticipantInterface;
use App\Shared\Application\AccountRemoval\RemovedAccount;
use Doctrine\DBAL\Connection;

/**
 * Allocation part of the account removal (ADR 052): the account's hospital grants and its pending hospital assignment requests are deleted. Decided requests stay with the account as their pseudonymous requester; the audit log keeps the grants.
 *
 * @psalm-suppress UnusedClass Tagged via AccountRemovalParticipantInterface.
 */
final readonly class AllocationAccountRemovalParticipant implements AccountRemovalParticipantInterface
{
    public function __construct(
        private Connection $connection,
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
        return [
            'access_grants' => $this->connection->executeStatement('DELETE FROM hospital_access_grant WHERE user_id = :user', ['user' => $account->id]),
            'pending_assignment_requests' => $this->connection->executeStatement(
                'DELETE FROM hospital_assignment_request WHERE requester_id = :user AND status = :pending',
                ['user' => $account->id, 'pending' => HospitalAssignmentRequestStatus::Pending->value],
            ),
        ];
    }
}
