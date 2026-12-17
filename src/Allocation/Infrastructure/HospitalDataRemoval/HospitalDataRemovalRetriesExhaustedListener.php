<?php

declare(strict_types=1);

namespace App\Allocation\Infrastructure\HospitalDataRemoval;

use App\Allocation\Application\HospitalDataRemoval\RemoveHospitalDataMessage;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;

/**
 * Ends a removal of a hospital's data as failed once Messenger gives up on its job (#2693). While a retry follows,
 * the run stays running with the failed step marked.
 *
 * @psalm-suppress UnusedClass Registered as an event listener.
 */
final readonly class HospitalDataRemovalRetriesExhaustedListener
{
    /** @psalm-suppress PossiblyUnusedMethod Wired by the container. */
    public function __construct(
        private HospitalDataRemovalOutcome $outcome,
        private LoggerInterface $logger,
    ) {
    }

    #[AsEventListener(event: WorkerMessageFailedEvent::class)]
    public function onMessageFailed(WorkerMessageFailedEvent $event): void
    {
        if ($event->willRetry()) {
            return;
        }

        $message = $event->getEnvelope()->getMessage();
        if (!$message instanceof RemoveHospitalDataMessage) {
            return;
        }

        try {
            $this->outcome->failed($message);
        } catch (\Throwable $e) {
            // Never break the worker here. The run stays running and the log names it.
            $this->logger->critical('hospital_data_removal.failure_not_recorded', [
                'hospital_id' => $message->hospitalId,
                'run_id' => $message->runId,
                'ex' => $e::class,
                'msg' => $e->getMessage(),
            ]);
        }
    }
}
