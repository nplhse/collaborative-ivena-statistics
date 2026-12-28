<?php

declare(strict_types=1);

namespace App\User\Application\LoginFailure;

use App\User\Domain\Entity\LoginFailureDaily;

/**
 * Failed sign-ins that happened close together in time (#2861). An incident ends when nothing is recorded for longer
 * than GAP_MINUTES. It is computed from the single failures and not stored; its id is the smallest id of its rows.
 *
 * As in LoginFailureDaily, attempts are failures plus refused attempts, and the distinct counts and the two maxima
 * look at attempts only.
 */
final readonly class LoginFailureIncident
{
    public const int GAP_MINUTES = 15;

    /** Smaller incidents are only counted, unless the account lock was involved: most of them are typing errors. */
    public const int MIN_ATTEMPTS = 5;

    public function __construct(
        public int $id,
        public \DateTimeImmutable $startedAt,
        public \DateTimeImmutable $endedAt,
        public int $failures,
        public int $refused,
        public int $lockThresholdsReached,
        public int $accountsLocked,
        public int $distinctIdentifiers,
        public int $distinctIps,
        public int $maxIpsPerIdentifier,
        public int $maxIdentifiersPerIp,
    ) {
    }

    public function attempts(): int
    {
        return $this->failures + $this->refused;
    }

    public function isListed(): bool
    {
        return $this->attempts() >= self::MIN_ATTEMPTS || $this->lockThresholdsReached > 0 || $this->accountsLocked > 0;
    }

    public function hasIdentifierFromManyIps(): bool
    {
        return $this->maxIpsPerIdentifier >= LoginFailureDaily::MANY_IPS_PER_IDENTIFIER;
    }

    public function hasIpAgainstManyIdentifiers(): bool
    {
        return $this->maxIdentifiersPerIp >= LoginFailureDaily::MANY_IDENTIFIERS_PER_IP;
    }

    public function isFlagged(): bool
    {
        return $this->hasIdentifierFromManyIps() || $this->hasIpAgainstManyIdentifiers();
    }
}
