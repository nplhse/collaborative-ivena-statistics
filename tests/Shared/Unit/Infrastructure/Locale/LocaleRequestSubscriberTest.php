<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\Infrastructure\Locale;

use App\Shared\Application\Locale\LocaleResolver;
use App\Shared\Infrastructure\Locale\LocaleCookieManager;
use App\Shared\Infrastructure\Locale\LocaleRequestSubscriber;
use App\User\Domain\Entity\User;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Translation\LocaleSwitcher;

/**
 * The step after the firewall that applies the stored account locale (#2443). Resolution order itself:
 * `LocaleResolverTest`; wiring over HTTP: `LocaleResolutionTest`.
 */
final class LocaleRequestSubscriberTest extends TestCase
{
    public function testTheStoredAccountLocaleReplacesTheBrowserLocaleAndSwitchesTheTranslator(): void
    {
        $switcher = new LocaleSwitcher('en', []);
        $request = $this->requestWithPreviousSession('en');

        $this->subscriber($this->tokenStorageFor(new User()->setLocale('de')), $switcher)
            ->onAuthenticatedRequest($this->mainRequestEvent($request));

        self::assertSame('de', $request->getLocale());
        self::assertSame('de', $switcher->getLocale());
    }

    public function testAUserWithoutStoredLocaleKeepsTheBrowserLocale(): void
    {
        $switcher = new LocaleSwitcher('en', []);
        $request = $this->requestWithPreviousSession('de');

        $this->subscriber($this->tokenStorageFor(new User()), $switcher)
            ->onAuthenticatedRequest($this->mainRequestEvent($request));

        self::assertSame('de', $request->getLocale());
        self::assertSame('en', $switcher->getLocale(), 'The switcher keeps what Symfony set; it is not called.');
    }

    public function testWithoutAPreviousSessionTheTokenIsNotRead(): void
    {
        $tokenStorage = $this->createMock(TokenStorageInterface::class);
        $tokenStorage->expects(self::never())->method('getToken');
        $request = Request::create('/');
        $request->setLocale('en');

        $this->subscriber($tokenStorage, new LocaleSwitcher('en', []))
            ->onAuthenticatedRequest($this->mainRequestEvent($request));

        self::assertSame('en', $request->getLocale());
    }

    public function testOnAStatelessRouteTheTokenIsNotRead(): void
    {
        $tokenStorage = $this->createMock(TokenStorageInterface::class);
        $tokenStorage->expects(self::never())->method('getToken');
        $request = $this->requestWithPreviousSession('en');
        $request->attributes->set('_stateless', true);

        $this->subscriber($tokenStorage, new LocaleSwitcher('en', []))
            ->onAuthenticatedRequest($this->mainRequestEvent($request));

        self::assertSame('en', $request->getLocale());
    }

    public function testSubRequestsAreLeftAlone(): void
    {
        $switcher = new LocaleSwitcher('en', []);
        $request = $this->requestWithPreviousSession('en');

        $this->subscriber($this->tokenStorageFor(new User()->setLocale('de')), $switcher)
            ->onAuthenticatedRequest(new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::SUB_REQUEST));

        self::assertSame('en', $request->getLocale());
        self::assertSame('en', $switcher->getLocale());
    }

    private function subscriber(TokenStorageInterface $tokenStorage, LocaleSwitcher $switcher): LocaleRequestSubscriber
    {
        $resolver = new LocaleResolver(new LocaleCookieManager(new MockClock('2026-05-15 10:00:00 UTC')));

        return new LocaleRequestSubscriber($resolver, $tokenStorage, $switcher);
    }

    private function tokenStorageFor(User $user): TokenStorage
    {
        $user->setUsername('locale-user');
        $tokenStorage = new TokenStorage();
        $tokenStorage->setToken(new UsernamePasswordToken($user, 'main', ['ROLE_USER']));

        return $tokenStorage;
    }

    private function requestWithPreviousSession(string $locale): Request
    {
        $session = new Session(new MockArraySessionStorage());
        $request = Request::create('/', cookies: [$session->getName() => 'session-id']);
        $request->setSession($session);
        $request->setLocale($locale);

        return $request;
    }

    private function mainRequestEvent(Request $request): RequestEvent
    {
        return new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);
    }
}
