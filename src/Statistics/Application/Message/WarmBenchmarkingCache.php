<?php

declare(strict_types=1);

namespace App\Statistics\Application\Message;

/**
 * Warms the benchmarking report cache after the projection changed (#2327). Idempotent: a second run only finds the
 * entries of the first.
 */
final readonly class WarmBenchmarkingCache
{
}
