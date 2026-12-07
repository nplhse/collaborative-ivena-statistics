<?php

declare(strict_types=1);

namespace App\Import\Application\Service;

use App\Import\Application\Contracts\ImportRerunParticipantInterface;
use App\Import\Application\DTO\ImportDataRemoval;
use App\Import\Domain\Entity\Import;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Removes the result data of earlier runs (or of an earlier attempt of the same run) before processing.
 *
 * The deletion is a commit of processing results: while a run is active it runs inside the
 * commit guard, so a superseded run can never delete data of a newer run.
 *
 * Rerun participants (ADR 050) see the earlier run's data first, in the same transaction as its removal.
 * Deleting an import does not come through here and calls no participant.
 */
final readonly class ImportPreviousRunCleanupService
{
    public function __construct(
        private EntityManagerInterface $em,
        private ImportRelatedDataCleanupService $relatedDataCleanup,
        private ImportRunCommitGuard $commitGuard,
        /** @var iterable<ImportRerunParticipantInterface> */
        #[AutowireIterator(ImportRerunParticipantInterface::TAG)]
        private iterable $rerunParticipants = [],
    ) {
    }

    public function cleanup(Import $import): void
    {
        $importId = (int) $import->getId();
        $rejectFilePath = $import->getRejectFilePath();

        $removal = $this->commitGuard->transactional($this->em, function () use ($import, $importId): ImportDataRemoval {
            $removal = $this->em->wrapInTransaction(function () use ($import, $importId): ImportDataRemoval {
                foreach ($this->rerunParticipants as $participant) {
                    $participant->beforeRerun($importId);
                }

                return $this->relatedDataCleanup->removeRows($import);
            });
            $import->resetForReimport();
            $this->em->flush();

            return $removal;
        });

        $this->relatedDataCleanup->completeRemoval($import, $removal, false);
        $this->relatedDataCleanup->deleteRejectFileAt($rejectFilePath, $importId);
    }
}
