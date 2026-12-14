<?php

declare(strict_types=1);

namespace App\Statistics\Application\MessageHandler;

use App\Statistics\Application\Message\WarmBenchmarkingCache;
use App\Statistics\Benchmarking\Application\BenchmarkingCacheWarmer;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class WarmBenchmarkingCacheHandler
{
    public function __construct(private BenchmarkingCacheWarmer $warmer)
    {
    }

    /** @psalm-suppress UnusedParam The message type selects the handler; it carries no data. */
    public function __invoke(WarmBenchmarkingCache $message): void
    {
        $this->warmer->warm();
    }
}
