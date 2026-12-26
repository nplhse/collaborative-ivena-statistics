<?php

declare(strict_types=1);

namespace App\Allocation\Infrastructure\HospitalDataRemoval;

use App\Allocation\Application\Contracts\HospitalDataSnapshotInvalidatorInterface;
use App\Allocation\Domain\Entity\Allocation;
use App\Allocation\Domain\Entity\Assessment;
use App\Allocation\Domain\Entity\ClosureInterval;
use App\Allocation\Domain\Entity\HospitalAccessGrant;
use App\Allocation\Domain\Entity\HospitalAssignmentRequest;
use App\Allocation\Domain\Entity\MciCase;
use App\Shared\Application\HospitalDataRemoval\HospitalDataRemovalParticipantInterface;
use App\Shared\Infrastructure\Audit\AuditPersonalValueEraser;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * Removes the Allocation context's data of a hospital (#1539, ADR 052 section 9) after its imports went: allocations
 * with their assessments, MCI cases and closures left after that (in imports of other hospitals, for example from
 * fixtures), the hospital access grants and the hospital assignment requests about it. The hospital row itself stays.
 * The audit entries of the deleted rows lose their `changes`.
 */
#[AsTaggedItem(priority: 50)]
final readonly class AllocationHospitalDataRemovalParticipant implements HospitalDataRemovalParticipantInterface
{
    /** Tables keyed by hospital, deleted in this order after the allocations and their assessments. */
    private const array TABLES = [
        'mci_cases' => 'mci_case',
        'closures' => 'closure_interval',
        'access_grants' => 'hospital_access_grant',
        'assignment_requests' => 'hospital_assignment_request',
        // Counts of the short names found in the hospital's files (#2646); the names themselves stay with the hospital.
        'short_name_sightings' => 'hospital_short_name_sighting',
    ];

    /** Audited rows whose audit entries are cleared before the deletion, and the query that selects their ids. */
    private const array CLEARED_BEFORE_DELETION = [
        Assessment::class => 'SELECT assessment_id FROM allocation WHERE hospital_id = :hospital AND assessment_id IS NOT NULL',
        Allocation::class => 'SELECT id FROM allocation WHERE hospital_id = :hospital',
        MciCase::class => 'SELECT id FROM mci_case WHERE hospital_id = :hospital',
        ClosureInterval::class => 'SELECT id FROM closure_interval WHERE hospital_id = :hospital',
    ];

    /** Assessments deleted per statement. */
    private const int ASSESSMENT_CHUNK_SIZE = 1000;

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
    public function label(): TranslatableInterface
    {
        return new TranslatableMessage('hospital_data_removal.step.allocation', [], 'allocation');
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
        foreach (self::CLEARED_BEFORE_DELETION as $entityClass => $idQuery) {
            $this->auditEraser->clearChangesOfEntitiesSelectedBy($entityClass, $idQuery, ['hospital' => $hospitalId]);
        }

        $removed = $this->removeAllocationsWithAssessments($hospitalId);
        foreach (self::TABLES as $item => $table) {
            $removed[$item] = (int) $this->connection->executeStatement(\sprintf('DELETE FROM %s WHERE hospital_id = :hospital', $table), ['hospital' => $hospitalId]);
        }

        $this->auditEraser->clearChangesOfEntities(HospitalAccessGrant::class, $grantIds);
        $this->auditEraser->clearChangesOfEntities(HospitalAssignmentRequest::class, $requestIds);
        $this->snapshotInvalidator->invalidate([$hospitalId]);

        return $removed;
    }

    /**
     * Deletes the allocations and then their assessments, which they reference without a cascade, in one transaction:
     * a retry finds no allocations any more, so the assessments must not stay behind.
     *
     * @return array{allocations: int, assessments: int}
     */
    private function removeAllocationsWithAssessments(int $hospitalId): array
    {
        return $this->connection->transactional(fn (Connection $connection): array => $this->deleteAllocationsWithAssessments($connection, $hospitalId));
    }

    /**
     * @return array{allocations: int, assessments: int}
     */
    private function deleteAllocationsWithAssessments(Connection $connection, int $hospitalId): array
    {
        /** @var list<int|string> $assessmentIds */
        $assessmentIds = $connection->fetchFirstColumn('SELECT assessment_id FROM allocation WHERE hospital_id = :hospital AND assessment_id IS NOT NULL', ['hospital' => $hospitalId]);
        $allocations = (int) $connection->executeStatement('DELETE FROM allocation WHERE hospital_id = :hospital', ['hospital' => $hospitalId]);

        $assessments = 0;
        foreach (array_chunk($assessmentIds, self::ASSESSMENT_CHUNK_SIZE) as $chunk) {
            $assessments += (int) $connection->executeStatement(\sprintf('DELETE FROM assessment WHERE id IN (%s)', implode(', ', array_fill(0, \count($chunk), '?'))), $chunk);
        }

        return ['allocations' => $allocations, 'assessments' => $assessments];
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
