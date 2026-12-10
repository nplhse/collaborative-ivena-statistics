<?php

declare(strict_types=1);

namespace App\Allocation\Infrastructure\HospitalDataRemoval;

use App\Allocation\Application\Event\HospitalDataRemovalFinished;
use App\Allocation\Application\HospitalDataRemoval\RemoveHospitalDataMessage;
use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Enum\HospitalDataRemovalStatus;
use App\Shared\Application\HospitalDataRemoval\HospitalDataRemovalParticipantInterface;
use App\Shared\Infrastructure\Audit\AuditContext;
use App\Shared\Infrastructure\Audit\Entity\AuditEntry;
use App\User\Domain\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Removes the data of a hospital (#1539, ADR 052 section 9): every participant in descending priority, then the
 * hospital is marked as done. The hospital row stays.
 *
 * The steps are not one transaction; every participant can run again and finds nothing left. The run records the
 * state of each step (HospitalDataRemovalProgress), so the person who started it can follow it; a retry skips the
 * finished steps. A participant that must wait (a running import) marks its step as waiting and makes the job retry;
 * any other failure marks the step and the run as failed, records the failed step in an audit entry and fails the
 * job, which the failure transport keeps for a retry. The finished removal records one audit entry
 * `hospital.data_removed` with the rows per step, without any removed value. Both ends dispatch
 * HospitalDataRemovalFinished, which tells the person who started the removal.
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
    public const int ROUTINE_VERSION = 1;

    /**
     * @param iterable<HospitalDataRemovalParticipantInterface> $participants
     *
     * @psalm-suppress PossiblyUnusedMethod Wired by the container.
     */
    public function __construct(
        private EntityManagerInterface $entityManager,
        private ManagerRegistry $registry,
        private AuditContext $auditContext,
        private ClockInterface $clock,
        private HospitalDataRemovalProgress $progress,
        private EventDispatcherInterface $events,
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
            $this->progress->finish($message->runId, HospitalDataRemovalStatus::Failed);
            $this->record($message, ['outcome' => AuditEntry::OUTCOME_FAILED, 'failed_step' => $step]);
            $this->finished($message, false);

            throw $exception;
        }

        // The participants deleted with SQL; entities still managed from before would point at removed rows.
        $entityManager = $this->openEntityManager();
        $entityManager->clear();
        $hospital = $entityManager->find(Hospital::class, $message->hospitalId);
        if ($hospital instanceof Hospital) {
            $hospital->completeDataRemoval($this->clock->now());
            $entityManager->flush();
        }

        $this->progress->finish($message->runId, HospitalDataRemovalStatus::Completed);
        $this->record($message, ['outcome' => AuditEntry::OUTCOME_SUCCESS, 'steps' => $steps]);
        $this->finished($message, true);
    }

    private function finished(RemoveHospitalDataMessage $message, bool $succeeded): void
    {
        $this->events->dispatch(new HospitalDataRemovalFinished($message->runId, $message->hospitalId, $message->requestedByUserId, $succeeded));
    }

    /**
     * @param array<string, mixed> $result
     */
    private function record(RemoveHospitalDataMessage $message, array $result): void
    {
        $entityManager = $this->openEntityManager();
        $entityManager->clear();
        $entityManager->persist(new AuditEntry(
            $this->clock->now(),
            $this->auditContext->ensureRequestId(static fn (): string => Uuid::v7()->toRfc4122()),
            null !== $message->requestedByUserId ? $entityManager->getReference(User::class, $message->requestedByUserId) : null,
            $this->auditContext->getOrigin() ?? AuditContext::ORIGIN_MESSENGER,
            'update',
            Hospital::class,
            (string) $message->hospitalId,
            [],
            [
                'intent' => self::INTENT,
                'intent_metadata' => ['routine_version' => self::ROUTINE_VERSION, ...$result],
            ],
            null,
        ));
        $entityManager->flush();
    }

    /** A failed participant can close the entity manager; the report is written with a fresh one. */
    private function openEntityManager(): EntityManagerInterface
    {
        if ($this->entityManager->isOpen()) {
            return $this->entityManager;
        }

        $entityManager = $this->registry->resetManager();
        if (!$entityManager instanceof EntityManagerInterface) {
            throw new \LogicException('No entity manager.');
        }

        return $entityManager;
    }
}
