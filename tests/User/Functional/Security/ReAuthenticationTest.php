<?php

declare(strict_types=1);

namespace App\Tests\User\Functional\Security;

use App\Tests\Support\Browser\CookieConsentTestHelper;
use App\User\Domain\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Browser\Test\HasBrowser;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Re-authentication through the login page (#2455): an action that needs `IS_AUTHENTICATED_RECENTLY` sends a session
 * restored from the remember-me cookie, or a sign-in older than two hours, to `/login`, which asks only for the password
 * of the signed-in account. The second factor afterwards: TwoFactorLoginTest. Which actions ask for it: the functional
 * tests of their controllers. Which account the form checks and where a POST returns to: LoginFormAuthenticatorTest.
 */
#[ResetDatabase]
final class ReAuthenticationTest extends WebTestCase
{
    use ClockSensitiveTrait;
    use CookieConsentTestHelper;
    use Factories;
    use HasBrowser;

    public function testARememberedSessionConfirmsOnlyThePasswordOfItsAccount(): void
    {
        $client = $this->rememberedSession();

        $client->request(Request::METHOD_GET, '/settings/password');

        self::assertRouteSame('app_login');
        self::assertSelectorTextContains('[data-test="re-authentication-account"]', 'Rita Remember');
        self::assertSelectorExists('[data-test="re-authentication-account"] [data-avatar="initials"]');
        self::assertSelectorExists('input[name="login[password]"]');
        self::assertSelectorNotExists('input[name="login[username]"]');
        self::assertSelectorNotExists('input[name="login[_remember_me]"]');
        self::assertSelectorNotExists('.alert');

        $client->submit($client->getCrawler()->selectButton('Continue')->form(['login[password]' => 'password']));

        self::assertRouteSame('app_settings_password');
    }

    public function testAWrongPasswordStaysOnTheReAuthentication(): void
    {
        $client = $this->rememberedSession();
        $client->request(Request::METHOD_GET, '/settings/password');

        $client->submit($client->getCrawler()->selectButton('Continue')->form(['login[password]' => 'wrong-password']));

        self::assertRouteSame('app_login');
        self::assertSelectorExists('[data-test="re-authentication-account"]');
        self::assertSelectorExists('.alert-danger');
    }

    public function testASignInIsRecentForTwoHours(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-12-17 08:00:00'));
        $this->createUser();
        $client = $this->browser()->client();
        $this->acceptEssentialCookiesOnly($client);
        $client->submit($client->request(Request::METHOD_GET, '/login')->selectButton('Sign in')->form([
            'login[username]' => 'remember-user',
            'login[password]' => 'password',
        ]));

        self::mockTime(new \DateTimeImmutable('2026-12-17 10:00:00'));
        $client->request(Request::METHOD_GET, '/settings/email');
        self::assertRouteSame('app_settings_email');

        self::mockTime(new \DateTimeImmutable('2026-12-17 10:00:01'));
        $client->request(Request::METHOD_GET, '/settings/email');
        self::assertRouteSame('app_login');
        self::assertSelectorExists('[data-test="re-authentication-account"]');

        $client->submit($client->getCrawler()->selectButton('Continue')->form(['login[password]' => 'password']));
        self::assertRouteSame('app_settings_email');
    }

    public function testARecentSignInIsSentHomeFromTheLoginPage(): void
    {
        $this->createUser();
        $client = $this->browser()->client();
        $this->acceptEssentialCookiesOnly($client);
        $client->submit($client->request(Request::METHOD_GET, '/login')->selectButton('Sign in')->form([
            'login[username]' => 'remember-user',
            'login[password]' => 'password',
        ]));
        $client->followRedirects(false);

        $client->request(Request::METHOD_GET, '/login');

        self::assertResponseRedirects('/');
    }

    /** Symfony stores the page to return to only for GET; a POST returns to the page that sent it. */
    public function testAFormSentWithPostReturnsToThePageThatSentIt(): void
    {
        $client = $this->rememberedSession();
        $client->followRedirects(false);

        $client->request(Request::METHOD_POST, '/settings/login-link', ['enabled' => '1'], server: ['HTTP_REFERER' => 'http://localhost/settings/login-link']);
        self::assertResponseRedirects('/login');

        $client->followRedirects();
        $client->request(Request::METHOD_GET, '/login');
        $client->submit($client->getCrawler()->selectButton('Continue')->form(['login[password]' => 'password']));

        self::assertRouteSame('app_settings_login_link_show');
        self::assertFalse(UserFactory::find(['username' => 'remember-user'])->isLoginLinkEnabled(), 'the POST is not repeated');
    }

    private function rememberedSession(): KernelBrowser
    {
        $this->createUser();
        $client = $this->browser()->client();
        $this->loginWithRememberMe($client, 'remember-user');
        $cookies = $this->extractRememberMeSessionCookies($client);
        $this->useRememberMeSessionOnly($client, $cookies['rememberMe'], $cookies['consentSubject']);

        return $client;
    }

    private function createUser(): void
    {
        UserFactory::createOne([
            'username' => 'remember-user',
            'email' => 'remember-user@example.test',
            'displayName' => 'Rita Remember',
            'isVerified' => true,
        ]);
    }
}
