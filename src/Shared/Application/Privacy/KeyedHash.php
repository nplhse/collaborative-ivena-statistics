<?php

declare(strict_types=1);

namespace App\Shared\Application\Privacy;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Pseudonymises client data such as IP addresses or email addresses for rate limiter keys and log context (#1982).
 * HMAC-SHA256 with the app secret, like LoginFailureRecorder: the same value always gives the same hash, but without
 * the secret it cannot be found by hashing every possible IPv4 address, as an unkeyed sha1() can.
 */
final readonly class KeyedHash
{
    public const string UNKNOWN = 'unknown';

    /** @psalm-suppress PossiblyUnusedMethod Built by the container. */
    public function __construct(
        #[Autowire(param: 'kernel.secret')]
        private string $secret,
    ) {
    }

    /**
     * @param string $purpose separates hashes of different kinds of value, e.g. "ip" or "email"
     */
    public function of(string $purpose, ?string $value): string
    {
        return hash_hmac('sha256', $purpose.':'.($value ?? self::UNKNOWN), $this->secret);
    }

    public function ofIp(?string $clientIp): string
    {
        return $this->of('ip', $clientIp);
    }
}
