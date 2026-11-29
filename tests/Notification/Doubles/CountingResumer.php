<?php

declare(strict_types=1);

namespace App\Tests\Notification\Doubles;

use App\Notification\Application\Contract\PendingDeliveryResumerInterface;

/**
 * Reports a fixed number of resumed deliveries.
 */
final readonly class CountingResumer implements PendingDeliveryResumerInterface
{
    public function __construct(private int $resumed)
    {
    }

    #[\Override]
    public function resume(): int
    {
        return $this->resumed;
    }
}
