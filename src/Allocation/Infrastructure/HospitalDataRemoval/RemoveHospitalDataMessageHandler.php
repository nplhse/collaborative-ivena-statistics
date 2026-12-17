<?php

declare(strict_types=1);

namespace App\Allocation\Infrastructure\HospitalDataRemoval;

use App\Allocation\Application\HospitalDataRemoval\RemoveHospitalDataMessage;
use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Enum\HospitalDataRemovalStatus;
use App\Shared\Application\HospitalDataRemoval\HospitalDataRemovalParticipantInterface;
use App\Shared\Infrastructure\Audit\Entity\AuditEntry;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;

/**
 * Removes the data of a hospital (#1539, ADR 052 section 9): every participant in descending priority, then the
 * hospital is marked as done. The hospital row stays.
 *
 * The steps are not one transaction; every participant can run again and finds nothing left. The run records the
 * state of each step (HospitalDataRemovalProgress), so the person who started it can follow it; a retry skips the
 * finished steps and runs a failed step again. A participant that must wait (a running import) marks its step as
 * waiting and makes the job retry. Any other failure marks only its step as failed and fails the job; the run stays
 * running while Messenger retries it. Once no retry follows, HospitalDataRemovalRetriesExhaustedListener ends the run
 * as failed, and the message stays in the failure transport for a manual retry (#2693). The run ends with one audit
 * entry `hospital.data_removed` (the rows per step, or the failed step, without any removed value) and one
 * HospitalDataRemovalFinished, which tells the person who started the removal (HospitalDataRemovalOutcome).
 *
 * @psalm-suppress UnusedClass Registered as a message handler.
 */
#[AsMessageHandler]
final readonly class RemoveHospitalDataMessageHandler
{
    public const string INTENT = AuditEntry::INTENT_HOSPITAL_DATA_REMOVED;

    /**
     * Version of the removal routine, stored in the audit entry. Raise it whenever a participant changes what the
     * removal does.
     */
    public const int ROUTINE_VERSION = 2;

    /**
     * @param iterable<HospitalDataRemovalParticipantInterface> $participants
     *
     * @psalm-suppress PossiblyUnusedMethod Wired by the container.
     */
    public function __construct(
        private EntityManagerInterface $entityManager,
        private HospitalDataRemovalProgress $progress,
        private HospitalDataRemovalOutcome $outcome,
        #[AutowireIterator(HospitalDataRemovalParticipantInterface::TAG)]
        private iterable $participants,
    ) {
    }

    public function __invoke(RemoveHospitalDataMessage $message): void
    {
        $hospital = $this->entityManager->find(Hospital::class, $message->hospitalId);
        if (!$hospital instanceof Hospital || !$hospital->isDataRemovalPending()) {
            return;
        }

        // A retry skips the steps that finished before; their counts stay in the run.
        $done = $this->progress->steps($message->runId);
        $steps = [];
        $step = null;
        try {
            foreach ($this->participants as $participant) {
                $step = $participant->key();
                if (HospitalDataRemovalStatus::Completed->value === ($done[$step]['status'] ?? null)) {
                    $steps[$step] = $done[$step]['counts'] ?? [];

                    continue;
                }

                $this->progress->step($message->runId, $step, HospitalDataRemovalStatus::Running);
                $steps[$step] = $participant->removeForHospital($message->hospitalId);
                $this->progress->step($message->runId, $step, HospitalDataRemovalStatus::Completed, $steps[$step]);
            }
        } catch (RecoverableMessageHandlingException $wait) {
            if (null !== $step) {
                $this->progress->step($message->runId, $step, HospitalDataRemovalStatus::Waiting);
            }

            throw $wait;
        } catch (\Throwable $exception) {
            if (null !== $step) {
                $this->progress->step($message->runId, $step, HospitalDataRemovalStatus::Failed);
            }

            throw $exception;
        }

        $this->outcome->completed($message, $steps);
    }
}
