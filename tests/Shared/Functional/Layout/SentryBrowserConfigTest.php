<?php

declare(strict_types=1);

namespace App\Tests\Shared\Functional\Layout;

use App\Shared\Domain\Entity\CookieConsent;
use App\Shared\Infrastructure\Consent\CookieConsentService;
use App\Shared\Infrastructure\Monitoring\Sentry\SentryMonitoringSettings;
use App\Shared\Infrastructure\Monitoring\Tunnel\CspReportSanitizer;
use App\Shared\Infrastructure\Monitoring\Tunnel\SentryTunnel;
use App\Shared\Infrastructure\Repository\CookieConsentRepository;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * The page carries the settings of the Sentry browser SDK only for signed-in users whose consent covers the browser
 * (#974); assets/lib/sentry-browser.js loads nothing without them.
 */
#[ResetDatabase]
final class SentryBrowserConfigTest extends WebTestCase
{
    use Factories;

    private const string DSN = 'https://public@o1.ingest.de.sentry.io/42';

    public function testASignedInUserWithTheConsentGetsTheSettingsAndTheTraceOfTheRequest(): void
    {
        $client = $this->clientWithSentry();
        $user = $this->signedIn($client, performance: true);

        $crawler = $client->request(Request::METHOD_GET, '/statistics/');

        self::assertResponseIsSuccessful();
        $meta = $crawler->filter('meta[name="sentry-browser"]');
        self::assertCount(1, $meta);
        $config = json_decode((string) $meta->attr('content'), true, 4, \JSON_THROW_ON_ERROR);
        self::assertIsArray($config);
        self::assertSame(self::DSN, $config['dsn']);
        self::assertSame('/monitoring/tunnel', $config['tunnel']);
        self::assertSame($user->getId(), $config['userId']);
        self::assertSame('app_stats_dashboard', $config['route']);
        self::assertSame(['dsn', 'tunnel', 'environment', 'release', 'tracesSampleRate', 'userId', 'route'], array_keys($config), 'nothing else, in particular no URL or name');
        self::assertCount(1, $crawler->filter('meta[name="sentry-trace"]'));
        self::assertCount(1, $crawler->filter('meta[name="baggage"]'));
    }

    public function testWithoutTheConsentThePageCarriesNoSettings(): void
    {
        $client = $this->clientWithSentry();
        $this->signedIn($client, performance: false);

        $crawler = $client->request(Request::METHOD_GET, '/statistics/');

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('meta[name="sentry-browser"]'));
        self::assertCount(0, $crawler->filter('meta[name="sentry-trace"]'));
    }

    public function testGuestsGetNoSettings(): void
    {
        $client = $this->clientWithSentry();

        $crawler = $client->request(Request::METHOD_GET, '/');

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('meta[name="sentry-browser"]'));
    }

    public function testWithoutSentryThePageCarriesNoSettings(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne(['username' => 'browser-user']);
        $client->loginUser($user);

        $crawler = $client->request(Request::METHOD_GET, '/statistics/');

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('meta[name="sentry-browser"]'));
    }

    public function testAnOlderPerformanceConsentIsAskedAgainAndSendsNothingFromTheBrowser(): void
    {
        $client = $this->clientWithSentry();
        $user = $this->signedIn($client, performance: true);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $consent = $entityManager->getRepository(CookieConsent::class)->findOneBy(['user' => $user]);
        self::assertInstanceOf(CookieConsent::class, $consent);
        new \ReflectionProperty(CookieConsent::class, 'consentVersion')->setValue($consent, 'v2');
        $entityManager->flush();

        $crawler = $client->request(Request::METHOD_GET, '/statistics/');

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('meta[name="sentry-browser"]'));
        self::assertSelectorTextContains('#cookie-consent-banner', 'We have extended the error and performance measurement to your browser.');
    }

    private function clientWithSentry(): KernelBrowser
    {
        $client = self::createClient();
        $client->disableReboot();
        self::getContainer()->set(SentryMonitoringSettings::class, new SentryMonitoringSettings(self::DSN));
        self::getContainer()->set(SentryTunnel::class, new SentryTunnel(new MockHttpClient(), new NullLogger(), new CspReportSanitizer(), self::DSN));

        return $client;
    }

    private function signedIn(KernelBrowser $client, bool $performance): User
    {
        $user = UserFactory::createOne(['username' => 'browser-user', 'locale' => 'en']);
        $service = new CookieConsentService(
            self::getContainer()->get(CookieConsentRepository::class),
            self::getContainer()->get(ClockInterface::class),
            '',
            new SentryMonitoringSettings(self::DSN),
        );
        $consent = $service->resolveForRequest(Request::create('/'), $user);
        $service->applyPreference($consent, true, $user, $performance);

        $client->getCookieJar()->set(new Cookie(CookieConsentService::SUBJECT_COOKIE_NAME, $consent->getSubjectId()));
        $client->loginUser($user);

        return $user;
    }
}
