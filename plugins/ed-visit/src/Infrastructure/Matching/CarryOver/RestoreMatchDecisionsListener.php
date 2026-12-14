<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Infrastructure\Matching\CarryOver;

use App\Import\Application\Event\ImportCompleted;
use Cois\Plugin\EdVisit\Application\Message\MatchEncountersMessage;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * After a successful run of an allocation import, restores the decisions kept before it (ADR 050, #2108), then
 * queues the matcher run for the days of the removed allocations; MatchAfterImportListener queues the one for the
 * new allocations. Runs before it (priority), so the matcher finds the restored decisions in place.
 *
 * A failed restore does not fail the import: it is logged, the carry-over stays pending for the next successful
 * run of the import (or until the retention period ends it), and no matcher run is queued for the removed
 * allocations' days.
 *
 * @psalm-suppress UnusedClass Registered as event listener.
 */
final readonly class RestoreMatchDecisionsListener
{
    public function __construct(
        private MatchDecisionRestorer $restorer,
        private MessageBusInterface $bus,
        private LoggerInterface $logger,
        private ManagerRegistry $doctrine,
    ) {
    }

    #[AsEventListener(event: ImportCompleted::class, priority: 10)]
    public function onImportCompleted(ImportCompleted $event): void
    {
        try {
            $restore = $this->restorer->restore($event->importId);
        } catch (\Throwable $e) {
            $this->logger->error('encounter.match.carry_over_failed', [
                'import_id' => $event->importId,
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);
            // The rolled-back transaction closes the entity manager; later listeners of the event need an open one.
            $this->doctrine->resetManager();

            return;
        }
        if (null === $restore) {
            return;
        }

        $result = $restore['result'];
        $this->logger->info('encounter.match.carried_over', [
            'import_id' => $event->importId,
            'hospital_id' => $restore['hospitalId'],
            'restored' => $result->restored,
            'dropped' => $result->dropped,
            'ambiguous' => $result->ambiguous,
            'validation_restored' => $result->validationRestored,
            'validation_dropped' => $result->validationDropped,
            'validation_ambiguous' => $result->validationAmbiguous,
        ]);

        if ([] !== $restore['days']) {
            $this->bus->dispatch(new MatchEncountersMessage($restore['hospitalId'], $restore['days']));
        }
    }
}
