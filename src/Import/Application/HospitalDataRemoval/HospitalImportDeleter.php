<?php

declare(strict_types=1);

namespace App\Import\Application\HospitalDataRemoval;

use App\Allocation\Domain\Entity\Allocation;
use App\Allocation\Domain\Entity\Assessment;
use App\Allocation\Domain\Entity\ClosureInterval;
use App\Allocation\Domain\Entity\MciCase;
use App\Import\Application\Contracts\ImportDeletionRefusedException;
use App\Import\Application\Contracts\ImportLookupInterface;
use App\Import\Application\Service\ImportDeletionService;
use App\Import\Application\Service\ImportRelatedDataCleanupService;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Entity\ImportReject;
use App\Import\Domain\Enum\ImportStatus;
use App\Shared\Infrastructure\Audit\AuditPersonalValueEraser;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;

/**
 * Deletes imports of a hospital whose data is removed (#1539), each through ImportDeletionService, as the key change
 * does: its data removers, allocations, closures, projection rows, rejects and files go with it. The audit entries of
 * the deleted imports and of their audited rows (rejects, allocations, assessments, MCI cases, closures) lose their
 * `changes` (ADR 052, section 9). Those of the rows are cleared just before each import is deleted, while the rows can
 * still be found by their import; a deletion that is refused afterwards is retried, so the rows still go.
 *
 * A running import, or one whose deletion is refused, stays; the job is retried later, and the imports already gone
 * are not touched again. The overview views are refreshed once at the end of the removal, not per import.
 */
final readonly class HospitalImportDeleter
{
    /** Wait before trying again; a running import ends or fails meanwhile. */
    private const int RETRY_DELAY_MS = 60_000;

    /** Audited rows deleted with an import, and the query that selects their ids. */
    private const array AUDITED_IMPORT_ROWS = [
        ImportReject::class => 'SELECT id FROM import_reject WHERE import_id = :import',
        Assessment::class => 'SELECT assessment_id FROM allocation WHERE import_id = :import AND assessment_id IS NOT NULL',
        Allocation::class => 'SELECT id FROM allocation WHERE import_id = :import',
        MciCase::class => 'SELECT id FROM mci_case WHERE import_id = :import',
        ClosureInterval::class => 'SELECT id FROM closure_interval WHERE import_id = :import',
    ];

    /** @psalm-suppress PossiblyUnusedMethod Wired by the container. */
    public function __construct(
        private EntityManagerInterface $entityManager,
        private ImportLookupInterface $imports,
        private ManagerRegistry $managerRegistry,
        private ImportDeletionService $deletionService,
        private ImportRelatedDataCleanupService $relatedDataCleanup,
        private AuditPersonalValueEraser $auditEraser,
    ) {
    }

    /**
     * @param list<int> $importIds in the order to delete
     *
     * @return int number of imports deleted
     *
     * @throws RecoverableMessageHandlingException when an import is still running or its deletion was refused
     */
    public function delete(int $hospitalId, array $importIds): int
    {
        $deleted = [];
        $waiting = 0;
        $refreshOverview = false;

        foreach ($importIds as $importId) {
            // Entities of an import deleted before (its allocations) must not stay managed, or the next flush meets
            // them pointing at a removed import.
            $this->entityManager->clear();
            $import = $this->imports->findById($importId);
            if (!$import instanceof Import) {
                continue;
            }

            if (ImportStatus::RUNNING === $import->getStatus()) {
                ++$waiting;

                continue;
            }

            foreach (self::AUDITED_IMPORT_ROWS as $entityClass => $idQuery) {
                $this->auditEraser->clearChangesOfEntitiesSelectedBy($entityClass, $idQuery, ['import' => $importId]);
            }

            try {
                $refreshOverview = $this->deletionService->delete($import, refreshMaterializedView: false) || $refreshOverview;
                $deleted[] = $importId;
            } catch (ImportDeletionRefusedException) {
                ++$waiting;
                // The removal rolled back; a failed transaction closes the entity manager.
                $this->managerRegistry->resetManager();
            }
        }

        $this->auditEraser->clearChangesOfEntities(Import::class, $deleted);
        if ($refreshOverview) {
            $this->relatedDataCleanup->refreshOverview(['import_ids' => $deleted, 'hospital_id' => $hospitalId]);
        }

        if ($waiting > 0) {
            throw new RecoverableMessageHandlingException(\sprintf('%d import(s) of hospital #%d are still running or were refused; retrying the removal.', $waiting, $hospitalId), retryDelay: self::RETRY_DELAY_MS, forceRetry: false);
        }

        return \count($deleted);
    }
}
