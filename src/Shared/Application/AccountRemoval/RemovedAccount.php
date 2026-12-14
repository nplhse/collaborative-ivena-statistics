<?php

declare(strict_types=1);

namespace App\Shared\Application\AccountRemoval;

/**
 * The account being removed (ADR 052), captured before its row is pseudonymised, so participants can find the copies
 * of its username and e-mail address that other tables hold. Never stored.
 */
final readonly class RemovedAccount
{
    public function __construct(
        public int $id,
        public string $username,
        public string $email,
    ) {
    }
}
