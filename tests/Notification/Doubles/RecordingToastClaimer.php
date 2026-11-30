<?php

declare(strict_types=1);

namespace App\Tests\Notification\Doubles;

use App\Notification\Application\Contract\NotificationToastClaimerInterface;
use App\Notification\Application\Inbox\ClaimedToast;

/**
 * Hands out a fixed list of toasts and records every claim.
 */
final class RecordingToastClaimer implements NotificationToastClaimerInterface
{
    /** @var list<array{int, string, int}> recipient id, time, limit */
    public array $claims = [];

    /**
     * @param list<ClaimedToast> $toasts
     */
    public function __construct(private readonly array $toasts = [])
    {
    }

    #[\Override]
    public function claim(int $recipientId, \DateTimeImmutable $now, int $limit): array
    {
        $this->claims[] = [$recipientId, $now->format('Y-m-d H:i:s'), $limit];

        return $this->toasts;
    }
}
