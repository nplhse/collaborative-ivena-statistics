<?php

declare(strict_types=1);

namespace App\Tests\Shared\Functional\Controller;

use App\Tests\Support\Foundry\DatabaseWebTestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * Entry points of the cookie banner and the cookie preferences.
 *
 * Moved to lower levels: what is stored for a decision, including that a performance choice is dropped while Sentry
 * is not used: Integration/Consent/CookieConsentServiceTest. Labels and notices: `make lint-trans`.
 */
final class CookieConsentControllerTest extends DatabaseWebTestCase
{
    public function testAPageSetsSubjectCookieAndShowsBannerForm(): void
    {
        $client = self::createClient();
        $crawler = $client->request(Request::METHOD_GET, '/login');

        self::assertResponseIsSuccessful();
        self::assertTrue($client->getResponse()->headers->has('Set-Cookie'));
        $cookies = $client->getResponse()->headers->all('Set-Cookie');
        self::assertTrue(
            array_any($cookies, static fn (string $c): bool => str_contains($c, 'consent_subject_id='))
        );

        self::assertGreaterThan(0, $crawler->filter('form[action="/cookies/banner"]')->count());
        self::assertGreaterThan(0, $crawler->filter('input[name="cookie_consent_banner[_token]"]')->count());
    }

    public function testBannerPostAcceptAllPersistsAnalyticsConsent(): void
    {
        $client = self::createClient();
        $crawler = $client->request(Request::METHOD_GET, '/login');

        self::assertResponseIsSuccessful();
        $token = $crawler->filter('input[name="cookie_consent_banner[_token]"]')->first()->attr('value');
        self::assertIsString($token);
        self::assertNotSame('', $token);

        $client->request(Request::METHOD_POST, '/cookies/banner', [
            'cookie_consent_banner' => [
                '_token' => $token,
                'target' => '/login',
                'all' => '',
            ],
        ]);

        self::assertResponseRedirects('/login');
        $crawlerAfter = $client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawlerAfter->filter('form[action="/cookies/banner"]'));
    }

    public function testPreferencesPageIsReachable(): void
    {
        $client = self::createClient();

        $client->request(Request::METHOD_GET, '/cookies/preferences');

        self::assertResponseIsSuccessful();
    }

    public function testSavePreferencesWithValidCsrfUpdatesConsent(): void
    {
        $client = self::createClient();
        $crawler = $client->request(Request::METHOD_GET, '/cookies/preferences');

        self::assertResponseIsSuccessful();
        $token = $crawler->filter('input[name="_token"]')->first()->attr('value');
        self::assertIsString($token);

        $client->request(Request::METHOD_POST, '/cookies/preferences', [
            '_token' => $token,
            'analytics' => '1',
        ]);

        self::assertResponseRedirects('/cookies/preferences');
        $client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('input[name="analytics"][checked]');
    }

    public function testWithoutSentryThereIsNoPerformanceOption(): void
    {
        $client = self::createClient();

        $client->request(Request::METHOD_GET, '/cookies/preferences');

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('input[name="performance"]');
    }
}
