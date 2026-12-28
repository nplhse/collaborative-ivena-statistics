<?php

declare(strict_types=1);

namespace App\Statistics\Application\Message;

/**
 * Warms the cached results of the public overview, closed department assignments and transport time profile (#3205).
 * Idempotent: a second run only finds the entries of the first.
 */
final readonly class WarmPublicViewsCache
{
}
