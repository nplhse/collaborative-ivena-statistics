<?php

declare(strict_types=1);

namespace App\Tests\Shared\Functional\Locale;

use App\Shared\Infrastructure\Locale\LocaleCookieManager;
use App\User\Domain\Factory\UserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Wiring of locale resolution and the locale switch over HTTP. The account locale is checked on more than one request:
 * `loginUser()` puts the token into the token storage for the first request only, later requests load it from the
 * session like a browser does (#2443).
 *
 * Moved to lower levels:
 * - resolution order (user locale, cookie, Accept-Language, fallbacks): Unit/Locale/LocaleResolverTest
 * - unsafe redirect targets (backslash, control characters, other hosts): Unit/UI/Http/SafeRedirectTargetResolverTest
 * - translated labels: `make lint-trans`
 */
#[ResetDatabase]
final class LocaleResolutionTest extends WebTestCase
{
    use Factories;

    public function testGuestWithGermanBrowserGetsGermanLocale(): void
    {
        $client = self::createClient();

        $client->request(Request::METHOD_GET, '/', server: [
            'HTTP_Accept-Language' => 'de-DE,de;q=0.9',
        ]);

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('html[lang="de"]');
    }

    public function testLoggedInUserWithExplicitLocaleIgnoresCookie(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne(['username' => 'de-user', 'locale' => 'de']);
        $client->loginUser($user);
        $client->getCookieJar()->set($this->createLocaleCookie('en'));

        $client->request(Request::METHOD_GET, '/settings');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('html[lang="de"]');
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function storedAccountLocaleWithoutCookie(): iterable
    {
        yield 'stored de, English browser' => ['de', 'en', 'Einstellungsbereiche'];
        yield 'stored en, German browser' => ['en', 'de-DE,de;q=0.9', 'Settings areas'];
    }

    #[DataProvider('storedAccountLocaleWithoutCookie')]
    public function testSignedInUserWithoutCookieGetsTheStoredAccountLocale(string $storedLocale, string $acceptLanguage, string $sectionsNavLabel): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne(['username' => 'stored-locale-user', 'locale' => $storedLocale]));

        foreach ([1, 2] as $requestNumber) {
            $this->requestSettings($client, $acceptLanguage);

            self::assertSelectorExists(\sprintf('html[lang="%s"]', $storedLocale), \sprintf('Request %d', $requestNumber));
            $this->assertSectionsNavLabel($client, $sectionsNavLabel);
        }

        self::assertNull($client->getCookieJar()->get(LocaleCookieManager::COOKIE_NAME));
    }

    public function testSignedInUserWithExplicitLocaleIgnoresCookieAlsoOnLaterRequests(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne(['username' => 'cookie-user', 'locale' => 'de']));
        $client->getCookieJar()->set($this->createLocaleCookie('en'));

        foreach ([1, 2] as $requestNumber) {
            $this->requestSettings($client, 'en');

            self::assertSelectorExists('html[lang="de"]', \sprintf('Request %d', $requestNumber));
            $this->assertSectionsNavLabel($client, 'Einstellungsbereiche');
        }
    }

    public function testSignedInUserWithoutStoredLocaleKeepsTheCookieAndThenTheBrowserLocale(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne(['username' => 'no-locale-user', 'locale' => null]));

        $this->requestSettings($client, 'de-DE,de;q=0.9');
        $this->requestSettings($client, 'de-DE,de;q=0.9');
        self::assertSelectorExists('html[lang="de"]');

        $client->getCookieJar()->set($this->createLocaleCookie('en'));
        $this->requestSettings($client, 'de-DE,de;q=0.9');
        self::assertSelectorExists('html[lang="en"]');
        $this->assertSectionsNavLabel($client, 'Settings areas');
    }

    public function testGuestCookieWinsOverTheBrowserLocale(): void
    {
        $client = self::createClient();
        $client->getCookieJar()->set($this->createLocaleCookie('en'));

        $client->request(Request::METHOD_GET, '/', server: ['HTTP_Accept-Language' => 'de-DE,de;q=0.9']);

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('html[lang="en"]');
    }

    public function testSwitchingWhileSignedInIsKeptWithoutTheCookie(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne(['username' => 'switching-user', 'locale' => 'de']));
        $this->requestSettings($client, 'de-DE,de;q=0.9');

        $client->request(Request::METHOD_GET, '/locale/switch/en?_target_path=/settings/account');
        self::assertResponseRedirects('/settings/account');
        UserFactory::assert()->exists(['username' => 'switching-user', 'locale' => 'en']);

        // A new browser of the same session: the switch is kept in the account, not only in the cookie.
        $client->getCookieJar()->expire(LocaleCookieManager::COOKIE_NAME);
        $this->requestSettings($client, 'de-DE,de;q=0.9');

        self::assertSelectorExists('html[lang="en"]');
        $this->assertSectionsNavLabel($client, 'Settings areas');
    }

    public function testLocaleSwitchSetsCookiePersistsUserLocaleAndRedirectsToSamePath(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne(['username' => 'switch-user', 'locale' => null]);
        $client->loginUser($user);

        $client->request(
            Request::METHOD_GET,
            '/locale/switch/de?_target_path=/settings',
        );

        self::assertResponseRedirects('/settings');

        $cookie = $client->getCookieJar()->get(LocaleCookieManager::COOKIE_NAME);
        self::assertNotNull($cookie);
        self::assertSame('de', $cookie->getValue());

        UserFactory::assert()->exists([
            'username' => 'switch-user',
            'locale' => 'de',
        ]);
    }

    public function testStatisticsExplorerSlugRouteWorksWithGermanLocale(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne(['username' => 'stats-user', 'roles' => ['ROLE_USER'], 'locale' => 'de']);
        $client->loginUser($user);

        $client->request(Request::METHOD_GET, '/statistics/analysis/explorer');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('html[lang="de"]');
    }

    public function testGuestLocaleSwitchWithoutTargetPathRedirectsToHome(): void
    {
        $client = self::createClient();

        $client->request(Request::METHOD_GET, '/locale/switch/de');

        self::assertResponseRedirects('/');

        $cookie = $client->getCookieJar()->get(LocaleCookieManager::COOKIE_NAME);
        self::assertNotNull($cookie);
        self::assertSame('de', $cookie->getValue());
    }

    public function testLoggedInUserLocaleSwitchWithoutTargetPathRedirectsToStatisticsDashboard(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne(['username' => 'redirect-user', 'roles' => ['ROLE_USER'], 'locale' => 'de']);
        $client->loginUser($user);

        $client->request(Request::METHOD_GET, '/locale/switch/en');

        self::assertResponseRedirects('/statistics/');
    }

    public function testLocaleSwitchUsesRefererWhenTargetPathIsMissing(): void
    {
        $client = self::createClient();

        $client->request(
            Request::METHOD_GET,
            '/locale/switch/de',
            server: ['HTTP_REFERER' => 'http://localhost/login'],
        );

        self::assertResponseRedirects('/login');
    }

    public function testGuestLocaleSwitchIgnoresTargetPathToAnotherHost(): void
    {
        $client = self::createClient();

        $client->request(Request::METHOD_GET, '/locale/switch/de?_target_path=//evil.example/');

        self::assertResponseRedirects('/');
    }

    private function requestSettings(KernelBrowser $client, string $acceptLanguage): void
    {
        $client->request(Request::METHOD_GET, '/settings/account', server: ['HTTP_Accept-Language' => $acceptLanguage]);

        self::assertResponseIsSuccessful();
    }

    /** Checks the translator, not only the request locale that `html[lang]` shows. */
    private function assertSectionsNavLabel(KernelBrowser $client, string $expected): void
    {
        self::assertSame($expected, $client->getCrawler()->filter('[data-testid="settings-section-nav"]')->attr('aria-label'));
    }

    private function createLocaleCookie(string $locale): \Symfony\Component\BrowserKit\Cookie
    {
        return new \Symfony\Component\BrowserKit\Cookie(
            LocaleCookieManager::COOKIE_NAME,
            $locale,
            null,
            '/',
        );
    }
}
