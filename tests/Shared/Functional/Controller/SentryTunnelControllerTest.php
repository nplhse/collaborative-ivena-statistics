<?php

declare(strict_types=1);

namespace App\Tests\Shared\Functional\Controller;

use App\Shared\Infrastructure\Consent\CookieConsentService;
use App\Shared\Infrastructure\Monitoring\Sentry\SentryMonitoringSettings;
use App\Shared\Infrastructure\Monitoring\Tunnel\CspReportSanitizer;
use App\Shared\Infrastructure\Monitoring\Tunnel\SentryTunnel;
use App\Shared\Infrastructure\Repository\CookieConsentRepository;
use App\User\Domain\Factory\UserFactory;
use Psr\Clock\ClockInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * The Sentry tunnel and CSP report endpoint (#974). Sentry is replaced by a mock HTTP client.
 */
#[ResetDatabase]
final class SentryTunnelControllerTest extends WebTestCase
{
    use Factories;

    private const string DSN = 'https://public@o1.ingest.de.sentry.io/42';

    /** @var list<array{string, string, array<string, mixed>}> */
    private array $sent = [];

    public function testBothEndpointsAreOffWithoutSentry(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne(['username' => 'tunnel-user']));

        $client->request(Request::METHOD_POST, '/monitoring/tunnel', [], [], [], $this->envelope(self::DSN));
        self::assertResponseStatusCodeSame(404);

        $client->request(Request::METHOD_POST, '/monitoring/csp-report', [], [], ['CONTENT_TYPE' => 'application/csp-report'], $this->cspReport());
        self::assertResponseStatusCodeSame(404);
    }

    public function testASignedInUsersEnvelopeIsForwardedWithoutCookies(): void
    {
        $client = $this->clientWithSentry();
        $this->signedInWithBrowserConsent($client, true);

        $client->request(Request::METHOD_POST, '/monitoring/tunnel', [], [], ['CONTENT_TYPE' => 'text/plain;charset=UTF-8'], $this->envelope(self::DSN));

        self::assertResponseStatusCodeSame(200);
        self::assertCount(1, $this->sent);
        [$method, $url, $options] = $this->sent[0];
        self::assertSame('POST', $method);
        self::assertSame('https://o1.ingest.de.sentry.io/api/42/envelope/', $url);
        self::assertSame($this->envelope(self::DSN), $options['body']);
        $headers = implode("\n", array_map(static fn (mixed $header): string => \is_string($header) ? $header : '', (array) ($options['headers'] ?? [])));
        self::assertStringNotContainsStringIgnoringCase('cookie', $headers);
        self::assertStringNotContainsStringIgnoringCase('forwarded', $headers);
        self::assertStringNotContainsString('127.0.0.1', $headers);
    }

    public function testGuestsCannotUseTheTunnel(): void
    {
        $client = $this->clientWithSentry();

        $client->request(Request::METHOD_POST, '/monitoring/tunnel', [], [], [], $this->envelope(self::DSN));

        self::assertResponseStatusCodeSame(401);
        self::assertSame([], $this->sent);
    }

    public function testUsersWithoutTheBrowserConsentCannotUseTheTunnel(): void
    {
        $client = $this->clientWithSentry();
        $this->signedInWithBrowserConsent($client, false);

        $client->request(Request::METHOD_POST, '/monitoring/tunnel', [], [], [], $this->envelope(self::DSN));

        self::assertResponseStatusCodeSame(403);
        self::assertSame([], $this->sent);
    }

    public function testEnvelopesOfAnotherDsnAreRejected(): void
    {
        $client = $this->clientWithSentry();
        $this->signedInWithBrowserConsent($client, true);

        $client->request(Request::METHOD_POST, '/monitoring/tunnel', [], [], [], $this->envelope('https://public@evil.example/42'));

        self::assertResponseStatusCodeSame(400);
        self::assertSame([], $this->sent);
    }

    public function testATooLargeEnvelopeIsRejectedBeforeItIsRead(): void
    {
        $client = $this->clientWithSentry();
        $this->signedInWithBrowserConsent($client, true);

        $client->request(Request::METHOD_POST, '/monitoring/tunnel', [], [], ['CONTENT_LENGTH' => (string) (SentryTunnel::MAX_ENVELOPE_BYTES + 1)], $this->envelope(self::DSN));

        self::assertResponseStatusCodeSame(413);
        self::assertSame([], $this->sent);
    }

    public function testACspReportIsForwardedWithoutItsQueryString(): void
    {
        $client = $this->clientWithSentry();

        $client->request(Request::METHOD_POST, '/monitoring/csp-report', [], [], ['CONTENT_TYPE' => 'application/csp-report'], $this->cspReport());

        self::assertResponseStatusCodeSame(201);
        self::assertCount(1, $this->sent);
        self::assertStringStartsWith('https://o1.ingest.de.sentry.io/api/42/security/?sentry_key=public', $this->sent[0][1]);
        self::assertSame('{"csp-report":{"document-uri":"https://localhost/statistics/","violated-directive":"img-src"}}', $this->sent[0][2]['body']);
        self::assertResponseNotHasCookie('PHPSESSID');
    }

    public function testCspReportsNeedTheirContentType(): void
    {
        $client = $this->clientWithSentry();

        $client->request(Request::METHOD_POST, '/monitoring/csp-report', [], [], ['CONTENT_TYPE' => 'text/plain'], $this->cspReport());

        self::assertResponseStatusCodeSame(415);
        self::assertSame([], $this->sent);
    }

    public function testCspReportsAreRateLimitedPerAddress(): void
    {
        $client = $this->clientWithSentry();

        for ($i = 0; $i < 21; ++$i) {
            $client->request(Request::METHOD_POST, '/monitoring/csp-report', [], [], ['CONTENT_TYPE' => 'application/csp-report'], $this->cspReport());
        }

        self::assertResponseStatusCodeSame(429);
        self::assertMatchesRegularExpression('/^[A-Z][a-z]{2}, \d{2} [A-Z][a-z]{2} \d{4} \d{2}:\d{2}:\d{2} GMT$/', (string) $client->getResponse()->headers->get('Retry-After'));
        self::assertCount(20, $this->sent);
    }

    private function clientWithSentry(): KernelBrowser
    {
        $client = self::createClient();
        $client->disableReboot();
        // An address of its own per test: the rate limiter storage outlives a test run.
        $client->setServerParameter('REMOTE_ADDR', '2001:db8::'.bin2hex(random_bytes(2)).':'.bin2hex(random_bytes(2)));
        $http = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $this->sent[] = [$method, $url, $options];

            return new MockResponse('', ['http_code' => str_contains($url, '/security/') ? 201 : 200]);
        });
        self::getContainer()->set(SentryTunnel::class, new SentryTunnel($http, new NullLogger(), new CspReportSanitizer(), self::DSN, 'test', '0.4.0'));
        self::getContainer()->set(SentryMonitoringSettings::class, new SentryMonitoringSettings(self::DSN));

        return $client;
    }

    /**
     * Signs a user in whose browser carries a consent decided under the current texts, with or without the error and
     * performance measurement.
     */
    private function signedInWithBrowserConsent(KernelBrowser $client, bool $performance): void
    {
        $user = UserFactory::createOne(['username' => 'tunnel-user']);
        $service = new CookieConsentService(
            self::getContainer()->get(CookieConsentRepository::class),
            self::getContainer()->get(ClockInterface::class),
            '',
            new SentryMonitoringSettings(self::DSN),
        );
        $request = Request::create('/');
        $consent = $service->resolveForRequest($request, $user);
        $service->applyPreference($consent, true, $user, $performance);

        $client->getCookieJar()->set(new Cookie(CookieConsentService::SUBJECT_COOKIE_NAME, $consent->getSubjectId()));
        $client->loginUser($user);
    }

    private function envelope(string $dsn): string
    {
        return json_encode(['event_id' => '9ec79c33ec9942ab8353589fcb2e04dc', 'dsn' => $dsn], \JSON_THROW_ON_ERROR)
            ."\n".'{"type":"event"}'."\n".'{"message":"boom"}';
    }

    private function cspReport(): string
    {
        return '{"csp-report":{"document-uri":"https://localhost/statistics/?hospital=3","violated-directive":"img-src","script-sample":"x"}}';
    }
}
