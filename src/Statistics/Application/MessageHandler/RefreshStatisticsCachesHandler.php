<?php

declare(strict_types=1);

namespace App\Statistics\Application\MessageHandler;

use App\Statistics\Application\Message\RefreshStatisticsCaches;
use App\Statistics\Application\Message\WarmBenchmarkingCache;
use App\Statistics\Application\Message\WarmCaseFlowCache;
use App\Statistics\Application\Message\WarmClosureVolumeBurdenCache;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeBurdenCache;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The warming messages are the same as after an import, so each of them runs and retries on its own.
 */
#[AsMessageHandler]
final readonly class RefreshStatisticsCachesHandler
{
    public function __construct(
        private ClosureVolumeBurdenCache $closureCache,
        private MessageBusInterface $messageBus,
    ) {
    }

    /** @psalm-suppress UnusedParam The message type selects the handler; it carries no data. */
    public function __invoke(RefreshStatisticsCaches $message): void
    {
        $this->messageBus->dispatch(new WarmBenchmarkingCache());
        $this->messageBus->dispatch(new WarmCaseFlowCache());

        // Closure results of an open period lag behind "now" and live 24 hours. Without clearing them, the warming
        // would find entries that expire shortly after it.
        $this->closureCache->clear();
        $this->messageBus->dispatch(new WarmClosureVolumeBurdenCache());
    }
}
