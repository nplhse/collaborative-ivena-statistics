<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\Infrastructure\Monitoring\Tunnel;

use App\Shared\Infrastructure\Monitoring\Tunnel\CspReportSanitizer;
use App\Shared\Infrastructure\Monitoring\Tunnel\SentryTunnel;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class SentryTunnelTest extends TestCase
{
    private const string DSN = 'https://public@o1.ingest.de.sentry.io/42';

    public function testForwardsAnEnvelopeOfTheProjectToItsHost(): void
    {
        $sent = [];
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$sent): MockResponse {
            $sent[] = [$method, $url, $options];

            return new MockResponse('{}', ['http_code' => 200]);
        });
        $envelope = $this->envelope(self::DSN);

        $result = $this->tunnel($client)->forwardEnvelope($envelope);

        self::assertSame(200, $result->statusCode);
        self::assertCount(1, $sent);
        [$method, $url, $options] = $sent[0];
        self::assertSame('POST', $method);
        self::assertSame('https://o1.ingest.de.sentry.io/api/42/envelope/', $url);
        self::assertSame($envelope, $options['body']);
        self::assertSame(['Content-Type: application/x-sentry-envelope'], $this->sentHeaders($options), 'no client headers, cookies or IP');
    }

    public function testRejectsEnvelopesOfOtherProjectsOrHostsWithoutSendingThem(): void
    {
        $client = new MockHttpClient(static fn (): MockResponse => self::fail('nothing may be sent'));
        $tunnel = $this->tunnel($client);

        self::assertSame(400, $tunnel->forwardEnvelope($this->envelope('https://public@evil.example/42'))->statusCode);
        self::assertSame(400, $tunnel->forwardEnvelope($this->envelope('https://public@o1.ingest.de.sentry.io/43'))->statusCode);
        self::assertSame(400, $tunnel->forwardEnvelope("{}\n{\"type\":\"event\"}\n{}")->statusCode, 'no DSN in the header');
        self::assertSame(400, $tunnel->forwardEnvelope('not an envelope')->statusCode);
        self::assertSame(400, $tunnel->forwardEnvelope('')->statusCode);
    }

    public function testRejectsTooLargeEnvelopes(): void
    {
        $client = new MockHttpClient(static fn (): MockResponse => self::fail('nothing may be sent'));
        $envelope = $this->envelope(self::DSN).str_repeat('x', SentryTunnel::MAX_ENVELOPE_BYTES);

        self::assertSame(413, $this->tunnel($client)->forwardEnvelope($envelope)->statusCode);
    }

    public function testPassesSentrysRateLimitOnToTheBrowser(): void
    {
        $client = new MockHttpClient(new MockResponse('', [
            'http_code' => 429,
            'response_headers' => ['Retry-After' => '60', 'X-Sentry-Rate-Limits' => '60:transaction:key', 'Set-Cookie' => 'x=y'],
        ]));

        $result = $this->tunnel($client)->forwardEnvelope($this->envelope(self::DSN));

        self::assertSame(429, $result->statusCode);
        self::assertSame(['retry-after' => '60', 'x-sentry-rate-limits' => '60:transaction:key'], $result->headers);
    }

    public function testAnUnreachableSentryIsLoggedAtInfoLevelAndAnswered503(): void
    {
        $logs = new TestHandler();
        $client = new MockHttpClient(static fn (): MockResponse => throw new TransportException('down'));

        $result = $this->tunnel($client, new Logger('test', [$logs]))->forwardEnvelope($this->envelope(self::DSN));

        self::assertSame(503, $result->statusCode);
        self::assertTrue($logs->hasInfoThatContains('sentry.tunnel.forward_failed'));
        self::assertFalse($logs->hasWarningRecords() || $logs->hasErrorRecords() || $logs->hasCriticalRecords());
    }

    public function testASentryServerErrorIsAnswered503(): void
    {
        $client = new MockHttpClient(new MockResponse('', ['http_code' => 502]));

        self::assertSame(503, $this->tunnel($client)->forwardEnvelope($this->envelope(self::DSN))->statusCode);
    }

    public function testForwardsTheSanitizedCspReportWithEnvironmentAndRelease(): void
    {
        $sent = [];
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$sent): MockResponse {
            $sent[] = [$url, $options];

            return new MockResponse('', ['http_code' => 201]);
        });

        $result = $this->tunnel($client)->forwardCspReport(
            '{"csp-report":{"document-uri":"https://stats.example/x?token=1","violated-directive":"img-src","script-sample":"s"}}',
        );

        self::assertSame(201, $result->statusCode);
        self::assertSame('https://o1.ingest.de.sentry.io/api/42/security/?sentry_key=public&sentry_environment=beta&sentry_release=0.4.0', $sent[0][0]);
        self::assertSame('{"csp-report":{"document-uri":"https://stats.example/x","violated-directive":"img-src"}}', $sent[0][1]['body']);
        self::assertSame(['Content-Type: application/csp-report'], $this->sentHeaders($sent[0][1]));
    }

    public function testRejectsInvalidAndTooLargeCspReports(): void
    {
        $client = new MockHttpClient(static fn (): MockResponse => self::fail('nothing may be sent'));
        $tunnel = $this->tunnel($client);

        self::assertSame(400, $tunnel->forwardCspReport('{"other":1}')->statusCode);
        self::assertSame(413, $tunnel->forwardCspReport(str_repeat(' ', SentryTunnel::MAX_CSP_REPORT_BYTES + 1))->statusCode);
    }

    public function testIsOffWithoutDsn(): void
    {
        $client = new MockHttpClient(static fn (): MockResponse => self::fail('nothing may be sent'));
        $tunnel = new SentryTunnel($client, new NullLogger(), new CspReportSanitizer(), '');

        self::assertFalse($tunnel->isEnabled());
        self::assertSame(404, $tunnel->forwardEnvelope($this->envelope(self::DSN))->statusCode);
        self::assertSame(404, $tunnel->forwardCspReport('{}')->statusCode);
    }

    private function tunnel(MockHttpClient $client, ?Logger $logger = null): SentryTunnel
    {
        return new SentryTunnel($client, $logger ?? new NullLogger(), new CspReportSanitizer(), self::DSN, 'beta', '0.4.0');
    }

    private function envelope(string $dsn): string
    {
        return json_encode(['event_id' => '9ec79c33ec9942ab8353589fcb2e04dc', 'dsn' => $dsn], \JSON_THROW_ON_ERROR)
            ."\n".'{"type":"event"}'."\n".'{"message":"boom"}';
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return list<string>
     */
    private function sentHeaders(array $options): array
    {
        $headers = $options['headers'] ?? [];
        self::assertIsArray($headers);

        return array_values(array_filter(
            array_map(static fn (mixed $header): string => \is_string($header) ? $header : '', $headers),
            static fn (string $header): bool => !str_starts_with(strtolower($header), 'accept:') && !str_starts_with(strtolower($header), 'content-length:'),
        ));
    }
}
