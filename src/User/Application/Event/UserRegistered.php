<?php

declare(strict_types=1);

namespace App\User\Application\Event;

final class UserRegistered
{
    public function __construct(
        public int $userId,
    ) {
    }
}
