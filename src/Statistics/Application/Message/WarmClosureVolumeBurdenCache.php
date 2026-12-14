<?php

declare(strict_types=1);

namespace App\Statistics\Application\Message;

/**
 * Warms the closure volume burden cache after a closure volume rebuild cleared it (#1012). Idempotent: warming twice
 * only finds the entries of the first run.
 */
final readonly class WarmClosureVolumeBurdenCache
{
    /**
     * @param list<int>|null $hospitalIds the hospitals the rebuild touched; null for all hospitals with closure data
     */
    public function __construct(public ?array $hospitalIds = null)
    {
    }
}
