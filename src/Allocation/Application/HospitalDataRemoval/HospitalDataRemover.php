<?php

declare(strict_types=1);

namespace App\Allocation\Application\HospitalDataRemoval;

use App\Allocation\Domain\Entity\Hospital;
use App\Shared\Application\HospitalDataRemoval\HospitalDataRemovalParticipantInterface;
use App\Shared\Infrastructure\Audit\AuditContext;
use App\User\Domain\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Starts the removal of a hospital's data (#1539, ADR 052 section 9) and previews what it takes.
 *
 * Requesting it marks the hospital at once: it no longer participates, has no responsible person, and uploads are
 * refused. The data itself is removed in the background (RemoveHospitalDataMessageHandler); the hospital row stays.
 */
final readonly class HospitalDataRemover
{
    /** Intent of the request; the background job records `hospital.data_removed`. */
    public const string REQUESTED_INTENT = 'hospital.data_removal_requested';

    /**
     * @param iterable<HospitalDataRemovalParticipantInterface> $participants
     *
     * @psalm-suppress PossiblyUnusedMethod Wired by the container.
     */
    public function __construct(
        private EntityManagerInterface $entityManager,
        private AuditContext $auditContext,
        private MessageBusInterface $bus,
        private ClockInterface $clock,
        #[AutowireIterator(HospitalDataRemovalParticipantInterface::TAG)]
        private iterable $participants,
    ) {
    }

    /**
     * Rows the removal would take, per participant and item; only items with rows.
     *
     * @return array<string, array<string, int>>
     */
    public function preview(Hospital $hospital): array
    {
        $hospitalId = $hospital->getId() ?? throw new \LogicException('Only a stored hospital has data.');
        $preview = [];
        foreach ($this->participants as $participant) {
            $counts = array_filter($participant->countForHospital($hospitalId), static fn (int $count): bool => $count > 0);
            if ([] !== $counts) {
                $preview[$participant->key()] = $counts;
            }
        }

        return $preview;
    }

    /**
     * @throws HospitalDataRemovalRefusedException when a removal of the hospital is already running
     */
    public function request(Hospital $hospital, ?User $requestedBy): void
    {
        if ($hospital->isDataRemovalPending()) {
            throw HospitalDataRemovalRefusedException::alreadyRunning();
        }

        $hospitalId = $hospital->getId() ?? throw new \LogicException('Only a stored hospital has data.');
        $hospital->requestDataRemoval($this->clock->now());

        $this->auditContext->beginIntent(self::REQUESTED_INTENT, ['hospital_id' => $hospitalId]);
        try {
            $this->entityManager->flush();
        } finally {
            $this->auditContext->endIntent();
        }

        $this->bus->dispatch(new RemoveHospitalDataMessage($hospitalId, $requestedBy?->getId()));
    }
}
