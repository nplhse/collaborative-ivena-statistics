<?php

declare(strict_types=1);

namespace App\Tests\Notification\Doubles;

use App\Notification\Application\Contract\NotificationReconcilerInterface;

/**
 * Returns a fixed number of published notifications and records every range it was asked for.
 */
final class RecordingReconciler implements NotificationReconcilerInterface
{
    /** @var list<array{string, string}> */
    public array $ranges = [];

    public function __construct(private readonly int $published)
    {
    }

    #[\Override]
    public function reconcile(\DateTimeImmutable $from, \DateTimeImmutable $to): int
    {
        $this->ranges[] = [$from->format('Y-m-d H:i:s'), $to->format('Y-m-d H:i:s')];

        return $this->published;
    }
}
