<?php

declare(strict_types=1);

namespace App\Statistics\Application\MessageHandler;

use App\Statistics\Application\Message\WarmCaseFlowCache;
use App\Statistics\CaseFlow\Application\CaseFlowCacheWarmer;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class WarmCaseFlowCacheHandler
{
    public function __construct(private CaseFlowCacheWarmer $warmer)
    {
    }

    /** @psalm-suppress UnusedParam The message type selects the handler; it carries no data. */
    public function __invoke(WarmCaseFlowCache $message): void
    {
        $this->warmer->warm();
    }
}
