<?php

declare(strict_types=1);

namespace App\User\Application\Event;

use Symfony\Component\Uid\Uuid;

/**
 * One activation of a participation. Each event carries its own activation id, so two activations notify twice
 * even within the same second, while the same event handled twice stays one notification (#1819).
 */
final readonly class UserBecameParticipant
{
    public string $activationId;

    /** @psalm-suppress PossiblyUnusedMethod */
    public function __construct(
        public int $userId,
    ) {
        $this->activationId = Uuid::v4()->toRfc4122();
    }
}
