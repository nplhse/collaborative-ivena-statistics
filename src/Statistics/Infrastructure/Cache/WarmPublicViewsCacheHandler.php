<?php

declare(strict_types=1);

namespace App\Statistics\Infrastructure\Cache;

use App\Statistics\Application\Message\WarmPublicViewsCache;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class WarmPublicViewsCacheHandler
{
    public function __construct(private PublicViewsCacheWarmer $warmer)
    {
    }

    /** @psalm-suppress UnusedParam The message type selects the handler; it carries no data. */
    public function __invoke(WarmPublicViewsCache $message): void
    {
        $this->warmer->warm();
    }
}
