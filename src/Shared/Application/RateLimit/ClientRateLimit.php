<?php

declare(strict_types=1);

namespace App\Shared\Application\RateLimit;

use App\Shared\Application\Privacy\KeyedHash;
use App\Shared\Infrastructure\Monitoring\Metrics\MetricCatalog;
use App\Shared\Infrastructure\Monitoring\Metrics\OperationalMetrics;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactory;

/**
 * Shared consume helpers for HTTP rate limiters (SEC-007). Key parts are keyed hashes (#1982), so the limiter cache
 * holds neither the IP address nor a hash that can be reversed by trying every address.
 */
final readonly class ClientRateLimit
{
    /** @psalm-suppress PossiblyUnusedMethod Built by the container. */
    public function __construct(
        private KeyedHash $keyedHash,
        private ?OperationalMetrics $metrics = null,
    ) {
    }

    public function acceptIp(RateLimiterFactory $factory, string $bucket, Request $request): bool
    {
        $key = sprintf('%s_%s', $bucket, $this->keyedHash->ofIp($request->getClientIp()));

        return $this->counted($bucket, $factory->create($key)->consume(1)->isAccepted());
    }

    public function acceptUserAndIp(
        RateLimiterFactory $factory,
        string $bucket,
        string $userIdentifier,
        Request $request,
    ): bool {
        $key = sprintf(
            '%s_%s_%s',
            $bucket,
            $this->keyedHash->of('user', $userIdentifier),
            $this->keyedHash->ofIp($request->getClientIp()),
        );

        return $this->counted($bucket, $factory->create($key)->consume(1)->isAccepted());
    }

    /**
     * A refused request counts towards `security.rate_limited` under the bucket name (#974); never the key.
     */
    private function counted(string $bucket, bool $accepted): bool
    {
        if (!$accepted) {
            $this->metrics?->count(MetricCatalog::SECURITY_RATE_LIMITED, ['limiter' => $bucket]);
        }

        return $accepted;
    }
}
