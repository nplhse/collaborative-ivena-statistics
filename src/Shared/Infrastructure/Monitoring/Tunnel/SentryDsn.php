<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Monitoring\Tunnel;

/**
 * The parts of a Sentry DSN the tunnel needs (#974): where to send envelopes and CSP reports, and whether an envelope
 * was made for this project. Format: `{scheme}://{public_key}@{host}[:{port}]/[{path}/]{project_id}`.
 *
 * @psalm-immutable
 */
final readonly class SentryDsn
{
    private function __construct(
        private string $scheme,
        private string $host,
        private ?int $port,
        private string $pathPrefix,
        private string $projectId,
        private string $publicKey,
    ) {
    }

    public static function tryFrom(?string $dsn): ?self
    {
        $dsn = trim((string) $dsn);
        if ('' === $dsn) {
            return null;
        }

        $parts = parse_url($dsn);
        if (false === $parts) {
            return null;
        }

        $scheme = strtolower($parts['scheme'] ?? '');
        $host = strtolower($parts['host'] ?? '');
        $publicKey = $parts['user'] ?? '';
        $path = trim($parts['path'] ?? '', '/');
        $lastSlash = strrpos($path, '/');
        $projectId = false === $lastSlash ? $path : substr($path, $lastSlash + 1);
        $pathPrefix = false === $lastSlash ? '' : substr($path, 0, $lastSlash);

        if (!\in_array($scheme, ['http', 'https'], true) || '' === $host || '' === $publicKey || 1 !== preg_match('/^\d+$/', $projectId)) {
            return null;
        }

        return new self($scheme, $host, $parts['port'] ?? null, $pathPrefix, $projectId, $publicKey);
    }

    /**
     * Whether a DSN (from an envelope header) belongs to the same project. The host is compared too, so the tunnel
     * never sends anything to a host other than the configured one.
     */
    public function matches(string $dsn): bool
    {
        $other = self::tryFrom($dsn);

        return $other instanceof self
            && $other->scheme === $this->scheme
            && $other->host === $this->host
            && $other->port === $this->port
            && $other->pathPrefix === $this->pathPrefix
            && $other->projectId === $this->projectId
            && $other->publicKey === $this->publicKey;
    }

    public function envelopeUrl(): string
    {
        return $this->apiUrl('envelope/');
    }

    /**
     * Sentry's endpoint for CSP violation reports, tagged with environment and release when given.
     */
    public function securityUrl(?string $environment, ?string $release): string
    {
        $query = array_filter(
            ['sentry_key' => $this->publicKey, 'sentry_environment' => $environment, 'sentry_release' => $release],
            static fn (?string $value): bool => null !== $value && '' !== $value,
        );

        return $this->apiUrl('security/').'?'.http_build_query($query);
    }

    private function apiUrl(string $endpoint): string
    {
        $origin = $this->scheme.'://'.$this->host.(null === $this->port ? '' : ':'.$this->port);
        $prefix = '' === $this->pathPrefix ? '' : '/'.$this->pathPrefix;

        return $origin.$prefix.'/api/'.$this->projectId.'/'.$endpoint;
    }
}
