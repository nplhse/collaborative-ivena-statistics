<?php

declare(strict_types=1);

namespace App\Allocation\Infrastructure\HospitalDataRemoval;

use App\Allocation\Application\Contracts\HospitalDataSnapshotInvalidatorInterface;
use App\Allocation\Domain\Entity\Allocation;
use App\Allocation\Domain\Entity\ClosureInterval;
use App\Allocation\Domain\Entity\HospitalAccessGrant;
use App\Allocation\Domain\Entity\HospitalAssignmentRequest;
use App\Allocation\Domain\Entity\MciCase;
use App\Shared\Application\HospitalDataRemoval\HospitalDataRemovalParticipantInterface;
use App\Shared\Infrastructure\Audit\AuditPersonalValueEraser;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * Removes the Allocation context's data of a hospital (#1539, ADR 052 section 9) after its imports went: allocations,
 * MCI cases and closures left without an import (for example from fixtures), the hospital access grants and the
 * hospital assignment requests about it. The hospital row itself stays. The audit entries of the deleted rows lose
 * their `changes`.
 *
 * @psalm-suppress UnusedClass Tagged via HospitalDataRemovalParticipantInterface.
 */
#[AsTaggedItem(priority: 50)]
final readonly class AllocationHospitalDataRemovalParticipant implements HospitalDataRemovalParticipantInterface
{
    /** Tables keyed by hospital, in the order they are deleted. */
    private const array TABLES = [
        'allocations' => 'allocation',
        'mci_cases' => 'mci_case',
        'closures' => 'closure_interval',
        'access_grants' => 'hospital_access_grant',
        'assignment_requests' => 'hospital_assignment_request',
    ];

    /** Audited entities among the tables above whose audit entries are cleared before the deletion, by table. */
    private const array CLEARED_BEFORE_DELETION = [
        'allocation' => Allocation::class,
        'mci_case' => MciCase::class,
        'closure_interval' => ClosureInterval::class,
    ];

    /** @psalm-suppress PossiblyUnusedMethod Wired by the container. */
    public function __construct(
        private Connection $connection,
        private AuditPersonalValueEraser $auditEraser,
        private HospitalDataSnapshotInvalidatorInterface $snapshotInvalidator,
    ) {
    }

    #[\Override]
    public function key(): string
    {
        return 'allocation';
    }

    #[\Override]
    public function countForHospital(int $hospitalId): array
    {
        return [
            'access_grants' => $this->count('hospital_access_grant', $hospitalId),
            'assignment_requests' => $this->count('hospital_assignment_request', $hospitalId),
        ];
    }

    #[\Override]
    public function removeForHospital(int $hospitalId): array
    {
        $grantIds = $this->ids('hospital_access_grant', $hospitalId);
        $requestIds = $this->ids('hospital_assignment_request', $hospitalId);
        foreach (self::CLEARED_BEFORE_DELETION as $table => $entityClass) {
            $this->auditEraser->clearChangesOfEntitiesSelectedBy($entityClass, \sprintf('SELECT id FROM %s WHERE hospital_id = :hospital', $table), ['hospital' => $hospitalId]);
        }

        $removed = [];
        foreach (self::TABLES as $item => $table) {
            $removed[$item] = $this->connection->executeStatement(\sprintf('DELETE FROM %s WHERE hospital_id = :hospital', $table), ['hospital' => $hospitalId]);
        }

        $this->auditEraser->clearChangesOfEntities(HospitalAccessGrant::class, $grantIds);
        $this->auditEraser->clearChangesOfEntities(HospitalAssignmentRequest::class, $requestIds);
        $this->snapshotInvalidator->invalidate([$hospitalId]);

        return $removed;
    }

    private function count(string $table, int $hospitalId): int
    {
        return (int) $this->connection->fetchOne(\sprintf('SELECT COUNT(*) FROM %s WHERE hospital_id = :hospital', $table), ['hospital' => $hospitalId]);
    }

    /**
     * @return list<int|string>
     */
    private function ids(string $table, int $hospitalId): array
    {
        /** @var list<int|string> $ids */
        $ids = $this->connection->fetchFirstColumn(\sprintf('SELECT id FROM %s WHERE hospital_id = :hospital', $table), ['hospital' => $hospitalId]);

        return $ids;
    }
}
