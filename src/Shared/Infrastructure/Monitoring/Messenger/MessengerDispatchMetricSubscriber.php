<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Monitoring\Messenger;

use App\Shared\Infrastructure\Monitoring\Metrics\MetricCatalog;
use App\Shared\Infrastructure\Monitoring\Metrics\OperationalMetrics;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Event\SendMessageToTransportsEvent;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;

/**
 * Counts messages sent to a transport (#974), so dispatched and handled messages (`messenger.messages`) can be
 * compared per transport. Retries sent back to their transport are not counted again.
 *
 * @psalm-suppress UnusedClass
 */
final readonly class MessengerDispatchMetricSubscriber
{
    public function __construct(
        private OperationalMetrics $metrics,
    ) {
    }

    #[AsEventListener]
    public function onSend(SendMessageToTransportsEvent $event): void
    {
        if ($event->getEnvelope()->last(RedeliveryStamp::class) instanceof \Symfony\Component\Messenger\Stamp\StampInterface) {
            return;
        }

        foreach (array_keys($event->getSenders()) as $transport) {
            $this->metrics->count(MetricCatalog::MESSENGER_DISPATCHED, ['transport' => (string) $transport]);
        }
    }
}
