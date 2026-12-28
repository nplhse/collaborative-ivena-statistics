<?php

declare(strict_types=1);

namespace App\Tests\User\Integration\Infrastructure\Security;

use App\Shared\Domain\Entity\CookieConsent;
use App\Shared\Infrastructure\Consent\CookieConsentService;
use App\Shared\Infrastructure\Repository\CookieConsentRepository;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Factory\UserFactory;
use App\User\Infrastructure\Security\LoginFormAuthenticator;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\AuthenticationMethod;
use Symfony\Component\Security\Core\Authentication\Token\RememberMeToken;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\AuthenticationMethodBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;

/**
 * Which account the login form asks for (#1355): the user badge decides the account and the login throttling key
 * (IP + identifier), so a username and the email of the same account count against the same limit. A re-authentication
 * (#2455) takes the account from the session and returns a POST to the page that sent it. The sign-in over HTTP and the
 * throttling itself: SecurityControllerTest; the re-authentication over HTTP: ReAuthenticationTest.
 */
final class LoginFormAuthenticatorTest extends DatabaseKernelTestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function identifiers(): iterable
    {
        yield 'the email in any case, with spaces around it' => ['  Alice@Example.TEST ', 'alice'];
        yield 'the username with spaces around it' => ['  alice  ', 'alice'];
        yield 'an unknown email stays as entered' => ['nobody@example.test', 'nobody@example.test'];
        yield 'an old username with an inner space' => ['John Doe', 'John Doe'];
    }

    #[DataProvider('identifiers')]
    public function testTheBadgeNamesTheAccountOfTheIdentifier(string $entered, string $expected): void
    {
        self::bootKernel();
        UserFactory::createOne(['username' => 'alice', 'email' => 'alice@example.test']);
        $request = $this->loginRequest($entered);

        $passport = self::getContainer()->get(LoginFormAuthenticator::class)->authenticate($request);

        self::assertSame($expected, $passport->getBadge(UserBadge::class)?->getUserIdentifier());
    }

    public function testThePasswordIsRecordedAsTheProvenMethod(): void
    {
        self::bootKernel();
        UserFactory::createOne(['username' => 'alice', 'email' => 'alice@example.test']);

        $passport = self::getContainer()->get(LoginFormAuthenticator::class)->authenticate($this->loginRequest('alice'));

        self::assertSame([AuthenticationMethod::PASSWORD], $passport->getBadge(AuthenticationMethodBadge::class)?->methods);
    }

    public function testAReAuthenticationChecksTheAccountOfTheSession(): void
    {
        self::bootKernel();
        $alice = UserFactory::createOne(['username' => 'alice', 'email' => 'alice@example.test']);
        UserFactory::createOne(['username' => 'bob', 'email' => 'bob@example.test']);
        self::getContainer()->get(TokenStorageInterface::class)->setToken(new RememberMeToken($alice, 'main'));

        $passport = self::getContainer()->get(LoginFormAuthenticator::class)->authenticate($this->loginRequest('bob'));

        self::assertSame('alice', $passport->getBadge(UserBadge::class)?->getUserIdentifier());
    }

    /**
     * @return iterable<string, array{?string, ?string}>
     */
    public static function referers(): iterable
    {
        yield 'a page of the application' => ['http://localhost/import/', 'http://localhost/import/'];
        yield 'a page of another site' => ['https://example.org/import/', null];
        yield 'no referer' => [null, null];
    }

    #[DataProvider('referers')]
    public function testAReAuthenticationOfAPostReturnsToTheReferringPageOfTheApplication(?string $referer, ?string $targetPath): void
    {
        self::bootKernel();
        $alice = UserFactory::createOne(['username' => 'alice']);
        $request = Request::create('http://localhost/import/bulk', Request::METHOD_POST, server: null === $referer ? [] : ['HTTP_REFERER' => $referer]);
        $request->setSession(new Session(new MockArraySessionStorage()));
        $request->getSession()->set('_security.main.target_path', 'http://localhost/an-earlier-page');

        $response = self::getContainer()->get(LoginFormAuthenticator::class)->startReAuthentication($request, new RememberMeToken($alice, 'main'));

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('/login', $response->getTargetUrl());
        self::assertSame($targetPath, $request->getSession()->get('_security.main.target_path'));
    }

    /** A POST of the login form by a visitor who has decided on cookies (the authenticator refuses others). */
    private function loginRequest(string $identifier): Request
    {
        $container = self::getContainer();
        $consent = new CookieConsent('subject-1')->setConsents(false);
        $container->get(CookieConsentRepository::class)->save($consent);

        $request = Request::create('/login', Request::METHOD_POST, ['login' => ['username' => $identifier, 'password' => 'password']]);
        $request->cookies->set($container->get(CookieConsentService::class)->subjectCookieName(), 'subject-1');
        $request->setSession(new Session(new MockArraySessionStorage()));

        return $request;
    }
}
