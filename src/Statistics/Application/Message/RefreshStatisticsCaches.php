<?php

declare(strict_types=1);

namespace App\Statistics\Application\Message;

/**
 * Queues the warming of the default statistics views, after a deploy and at the start of a month (#3205). Idempotent: results that
 * are still valid are only found, not computed again; the closure results are always computed again.
 */
final readonly class RefreshStatisticsCaches
{
}
