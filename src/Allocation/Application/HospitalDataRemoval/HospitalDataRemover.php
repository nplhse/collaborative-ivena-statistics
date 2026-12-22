<?php

declare(strict_types=1);

namespace App\Allocation\Application\HospitalDataRemoval;

use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Entity\HospitalDataRemovalRun;
use App\Shared\Application\HospitalDataRemoval\HospitalDataRemovalParticipantInterface;
use App\Shared\Application\Plugin\RemovedPluginsInterface;
use App\Shared\Infrastructure\Audit\AuditContext;
use App\User\Domain\Entity\User;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Starts the removal of a hospital's data (#1539, ADR 052 section 9) and previews what it takes.
 *
 * Requesting it marks the hospital at once: it no longer participates, has no responsible person, and uploads are
 * refused. A run records the progress per step for the person who started it. The data itself is removed in the
 * background (RemoveHospitalDataMessageHandler); the hospital row stays.
 *
 * While a plugin is removed with its data kept, no removal starts: its participant is missing, so its data of the
 * hospital would stay (ADR 057, #2873). #2888 lifts this with a table list of the plugin tables.
 */
final readonly class HospitalDataRemover
{
    /** Intent of the request; the background job records `hospital.data_removed`. */
    public const string REQUESTED_INTENT = 'hospital.data_removal_requested';

    /**
     * @param iterable<HospitalDataRemovalParticipantInterface> $participants
     */
    public function __construct(
        private EntityManagerInterface $entityManager,
        private AuditContext $auditContext,
        private MessageBusInterface $bus,
        private ClockInterface $clock,
        #[AutowireIterator(HospitalDataRemovalParticipantInterface::TAG)]
        private iterable $participants,
        private RemovedPluginsInterface $removedPlugins,
    ) {
    }

    /**
     * Migration namespaces of the removed plugins that block a removal; empty when it may start.
     *
     * @return list<string>
     */
    public function blockingPlugins(): array
    {
        return $this->removedPlugins->namespaces();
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
     * @return HospitalDataRemovalRun the run, which the person who started it can follow
     *
     * @throws HospitalDataRemovalRefusedException when a removal of the hospital is already running or a plugin is
     *                                             removed with its data kept
     */
    public function request(Hospital $hospital, ?User $requestedBy): HospitalDataRemovalRun
    {
        $hospitalId = $hospital->getId() ?? throw new \LogicException('Only a stored hospital has data.');

        $blocking = $this->blockingPlugins();
        if ([] !== $blocking) {
            throw HospitalDataRemovalRefusedException::pluginRemoved($blocking);
        }

        // The row lock makes a parallel request wait and then see the pending removal (#2690). The refusal leaves the
        // callback without an exception, because wrapInTransaction() closes the entity manager on one.
        $run = $this->entityManager->wrapInTransaction(function () use ($hospital, $hospitalId, $requestedBy): ?HospitalDataRemovalRun {
            $this->entityManager->refresh($hospital, LockMode::PESSIMISTIC_WRITE);
            if ($hospital->isDataRemovalPending()) {
                return null;
            }

            $now = $this->clock->now();
            $hospital->requestDataRemoval($now);
            $run = new HospitalDataRemovalRun($hospital, $requestedBy, $this->stepKeys(), $now);
            $this->entityManager->persist($run);

            $this->auditContext->beginIntent(self::REQUESTED_INTENT, ['hospital_id' => $hospitalId]);
            try {
                $this->entityManager->flush();
            } finally {
                $this->auditContext->endIntent();
            }

            return $run;
        });

        if (!$run instanceof HospitalDataRemovalRun) {
            throw HospitalDataRemovalRefusedException::alreadyRunning();
        }

        $runId = $run->getId() ?? throw new \LogicException('The run was not stored.');
        $this->bus->dispatch(new RemoveHospitalDataMessage($hospitalId, $runId, $requestedBy?->getId()));

        return $run;
    }

    /**
     * The step keys in the order the participants run, for the run and the page that follows it.
     *
     * @return list<string>
     */
    public function stepKeys(): array
    {
        $keys = [];
        foreach ($this->participants as $participant) {
            $keys[] = $participant->key();
        }

        return $keys;
    }
}
