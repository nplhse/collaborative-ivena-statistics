<?php

declare(strict_types=1);

namespace App\Statistics\Application\Message;

/**
 * Warms the Case Flow result cache after the projection changed (#2346). Idempotent: a second run only finds the
 * entries of the first.
 */
final readonly class WarmCaseFlowCache
{
}
