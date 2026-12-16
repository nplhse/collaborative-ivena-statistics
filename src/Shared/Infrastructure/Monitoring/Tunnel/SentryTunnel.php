<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Monitoring\Tunnel;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Forwards what the browser sends for Sentry through the application's own origin (#974): envelopes of the browser
 * SDK (`tunnel` option) and CSP violation reports. Sentry then sees the server, never the visitor's IP address, and
 * blockers do not drop the requests.
 *
 * Only envelopes for the configured DSN are forwarded, and only to its host, so the endpoint is no open proxy. The
 * request body is the only thing forwarded: no cookies, no client headers. A failure to reach Sentry is logged at
 * info level (kept out of Sentry, which may be the part that is down) and never becomes an error.
 */
final readonly class SentryTunnel
{
    /** Paths of the two endpoints (SentryTunnelController); the CSP report path also goes into the CSP header. */
    public const string TUNNEL_PATH = '/monitoring/tunnel';
    public const string CSP_REPORT_PATH = '/monitoring/csp-report';

    public const int MAX_ENVELOPE_BYTES = 512 * 1024;
    public const int MAX_CSP_REPORT_BYTES = 32 * 1024;

    /** Response headers of Sentry that tell the browser SDK to back off. */
    private const array FORWARDED_RESPONSE_HEADERS = ['retry-after', 'x-sentry-rate-limits'];

    private const array REQUEST_OPTIONS = ['timeout' => 2.0, 'max_duration' => 5.0, 'max_redirects' => 0];

    private ?SentryDsn $dsn;

    /** @psalm-suppress PossiblyUnusedMethod Autowired. */
    public function __construct(
        private HttpClientInterface $httpClient,
        private LoggerInterface $logger,
        private CspReportSanitizer $cspReportSanitizer = new CspReportSanitizer(),
        #[Autowire('%env(default::SENTRY_DSN)%')]
        ?string $dsn = null,
        #[Autowire('%env(default:kernel.environment:SENTRY_ENVIRONMENT)%')]
        private ?string $environment = null,
        #[Autowire('%env(default:app.version:SENTRY_RELEASE)%')]
        private ?string $release = null,
    ) {
        $this->dsn = SentryDsn::tryFrom($dsn);
    }

    public function isEnabled(): bool
    {
        return $this->dsn instanceof SentryDsn;
    }

    public function forwardEnvelope(string $envelope): TunnelResult
    {
        if (!$this->dsn instanceof SentryDsn) {
            return TunnelResult::status(404);
        }
        if (\strlen($envelope) > self::MAX_ENVELOPE_BYTES) {
            return TunnelResult::status(413);
        }
        if (!$this->dsn->matches($this->envelopeDsn($envelope) ?? '')) {
            return TunnelResult::status(400);
        }

        return $this->send('envelope', $this->dsn->envelopeUrl(), 'application/x-sentry-envelope', $envelope);
    }

    public function forwardCspReport(string $body): TunnelResult
    {
        if (!$this->dsn instanceof SentryDsn) {
            return TunnelResult::status(404);
        }
        if (\strlen($body) > self::MAX_CSP_REPORT_BYTES) {
            return TunnelResult::status(413);
        }

        $report = $this->cspReportSanitizer->sanitize($body);
        if (null === $report) {
            return TunnelResult::status(400);
        }

        return $this->send('csp_report', $this->dsn->securityUrl($this->environment, $this->release), 'application/csp-report', $report);
    }

    /**
     * The envelope header is the first line, a JSON object; the browser SDK puts its DSN there when it uses a tunnel.
     */
    private function envelopeDsn(string $envelope): ?string
    {
        $headerLine = strtok($envelope, "\n");
        if (false === $headerLine) {
            return null;
        }

        try {
            $header = json_decode($headerLine, true, 4, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        return \is_array($header) && \is_string($header['dsn'] ?? null) ? $header['dsn'] : null;
    }

    private function send(string $kind, string $url, string $contentType, string $body): TunnelResult
    {
        try {
            $response = $this->httpClient->request('POST', $url, [
                ...self::REQUEST_OPTIONS,
                'headers' => ['Content-Type' => $contentType],
                'body' => $body,
            ]);
            $status = $response->getStatusCode();
            $received = $response->getHeaders(false);
            $headers = [];
            foreach (self::FORWARDED_RESPONSE_HEADERS as $name) {
                $value = implode(', ', $received[$name] ?? []);
                // Printable ASCII only: Sentry's back-off headers are numbers and short tokens.
                if ('' !== $value && 1 === preg_match('/^[\x20-\x7E]+$/D', $value)) {
                    $headers[$name] = $value;
                }
            }
        } catch (ExceptionInterface $e) {
            $this->logger->info('sentry.tunnel.forward_failed', ['kind' => $kind, 'reason' => 'transport', 'exception' => $e::class]);

            return TunnelResult::status(503);
        }

        if ($status >= 500) {
            $this->logger->info('sentry.tunnel.forward_failed', ['kind' => $kind, 'reason' => 'status', 'status' => $status]);

            return TunnelResult::status(503);
        }

        return new TunnelResult($status, $headers);
    }
}
