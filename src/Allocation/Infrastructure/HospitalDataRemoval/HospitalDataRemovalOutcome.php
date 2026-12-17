<?php

declare(strict_types=1);

namespace App\Allocation\Infrastructure\HospitalDataRemoval;

use App\Allocation\Application\Event\HospitalDataRemovalFinished;
use App\Allocation\Application\HospitalDataRemoval\RemoveHospitalDataMessage;
use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Enum\HospitalDataRemovalStatus;
use App\Shared\Infrastructure\Audit\AuditContext;
use App\Shared\Infrastructure\Audit\Entity\AuditEntry;
use App\User\Domain\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Ends a removal of a hospital's data (#1539, #2693): finishes the run, records the one audit entry
 * `hospital.data_removed` and dispatches HospitalDataRemovalFinished. The job ends a completed removal; a failed one
 * ends only when Messenger gives up on the job (HospitalDataRemovalRetriesExhaustedListener).
 */
final readonly class HospitalDataRemovalOutcome
{
    /** @psalm-suppress PossiblyUnusedMethod Wired by the container. */
    public function __construct(
        private EntityManagerInterface $entityManager,
        private ManagerRegistry $registry,
        private AuditContext $auditContext,
        private ClockInterface $clock,
        private HospitalDataRemovalProgress $progress,
        private EventDispatcherInterface $events,
    ) {
    }

    /**
     * @param array<string, array<string, int>> $steps rows removed per step and item
     */
    public function completed(RemoveHospitalDataMessage $message, array $steps): void
    {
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

    /**
     * @return bool false when the run is unknown or already final, or the hospital's removal is no longer pending
     */
    public function failed(RemoveHospitalDataMessage $message): bool
    {
        if ($this->progress->status($message->runId)?->isFinal() ?? true) {
            return false;
        }

        $entityManager = $this->openEntityManager();
        $entityManager->clear();
        $hospital = $entityManager->find(Hospital::class, $message->hospitalId);
        if (!$hospital instanceof Hospital || !$hospital->isDataRemovalPending()) {
            return false;
        }

        $failedStep = array_find_key($this->progress->steps($message->runId), fn ($state): bool => HospitalDataRemovalStatus::Failed->value === $state['status']);

        $this->progress->finish($message->runId, HospitalDataRemovalStatus::Failed);
        $this->record($message, ['outcome' => AuditEntry::OUTCOME_FAILED, 'failed_step' => $failedStep]);
        $this->finished($message, false);

        return true;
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
                'intent' => RemoveHospitalDataMessageHandler::INTENT,
                'intent_metadata' => ['routine_version' => RemoveHospitalDataMessageHandler::ROUTINE_VERSION, ...$result],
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
