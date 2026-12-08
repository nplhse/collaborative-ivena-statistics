<?php

declare(strict_types=1);

namespace App\Statistics\Application\MessageHandler;

use App\Statistics\Application\Message\WarmClosureVolumeBurdenCache;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeBurdenWarmer;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class WarmClosureVolumeBurdenCacheHandler
{
    public function __construct(private ClosureVolumeBurdenWarmer $warmer)
    {
    }

    public function __invoke(WarmClosureVolumeBurdenCache $message): void
    {
        $this->warmer->warm($message->hospitalIds);
    }
}
