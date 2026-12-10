<?php

declare(strict_types=1);

namespace App\Import\Application\HospitalDataRemoval;

use App\Import\Application\Contracts\ImportDeletionRefusedException;
use App\Import\Application\Service\ImportDeletionService;
use App\Import\Application\Service\ImportRelatedDataCleanupService;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Enum\ImportStatus;
use App\Shared\Infrastructure\Audit\AuditPersonalValueEraser;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;

/**
 * Deletes imports of a hospital whose data is removed (#1539), each through ImportDeletionService, as the key change
 * does: its data removers, allocations, closures, projection rows, rejects and files go with it. The audit entries of
 * the deleted imports lose their `changes` (ADR 052, section 9).
 *
 * A running import, or one whose deletion is refused, stays; the job is retried later, and the imports already gone
 * are not touched again. The overview views are refreshed once at the end of the removal, not per import.
 */
final readonly class HospitalImportDeleter
{
    /** Wait before trying again; a running import ends or fails meanwhile. */
    private const int RETRY_DELAY_MS = 60_000;

    /** @psalm-suppress PossiblyUnusedMethod Wired by the container. */
    public function __construct(
        private EntityManagerInterface $entityManager,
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
            $import = $this->entityManager->find(Import::class, $importId);
            if (!$import instanceof Import) {
                continue;
            }

            if (ImportStatus::RUNNING === $import->getStatus()) {
                ++$waiting;

                continue;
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
