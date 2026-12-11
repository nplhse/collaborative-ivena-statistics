<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Monitoring\Tunnel;

/**
 * What the tunnel answers the browser: Sentry's status (or its own when it did not forward) and Sentry's back-off
 * headers.
 */
final readonly class TunnelResult
{
    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        public int $statusCode,
        public array $headers = [],
    ) {
    }

    public static function status(int $statusCode): self
    {
        return new self($statusCode);
    }
}
