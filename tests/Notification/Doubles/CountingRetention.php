<?php

declare(strict_types=1);

namespace App\Tests\Notification\Doubles;

use App\Notification\Application\Contract\NotificationRetentionInterface;
use App\Notification\Application\Retention\NotificationRetentionResult;

/**
 * Returns a fixed result and counts its runs.
 */
final class CountingRetention implements NotificationRetentionInterface
{
    public int $runs = 0;

    public function __construct(private readonly NotificationRetentionResult $result = new NotificationRetentionResult(0, 0, 0))
    {
    }

    #[\Override]
    public function run(): NotificationRetentionResult
    {
        ++$this->runs;

        return $this->result;
    }
}
