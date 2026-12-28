<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\Infrastructure\Maintenance;

use App\Shared\Infrastructure\Maintenance\MaintenanceMode;
use App\Shared\Infrastructure\Maintenance\MaintenanceModeListener;
use App\User\Domain\Entity\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

/**
 * Who gets past the maintenance page (#1680, ADR 046). The wiring (firewall order, real routes, the impersonation
 * firewall) stays in `Functional\Maintenance\MaintenanceModeTest`.
 */
final class MaintenanceModeListenerTest extends TestCase
{
    private string $flagFile;

    private TokenStorage $tokenStorage;

    protected function setUp(): void
    {
        $this->flagFile = sys_get_temp_dir().'/maintenance-listener-'.bin2hex(random_bytes(4)).'/enabled';
        $this->tokenStorage = new TokenStorage();
    }

    protected function tearDown(): void
    {
        new MaintenanceMode($this->flagFile)->disable();
        @rmdir(\dirname($this->flagFile));
    }

    public function testWithoutTheFlagEveryRequestPasses(): void
    {
        $event = $this->event(self::request('app_home'));

        $this->listener(enabled: false)($event);

        self::assertNull($event->getResponse());
    }

    public function testASubRequestPasses(): void
    {
        $event = $this->event(self::request('app_home'), HttpKernelInterface::SUB_REQUEST);

        $this->listener()($event);

        self::assertNull($event->getResponse());
    }

    public function testAVisitorGetsTheMaintenancePageWith503(): void
    {
        $event = $this->event(self::request('app_home'));

        $this->listener()($event);

        $response = $event->getResponse();
        self::assertInstanceOf(Response::class, $response);
        self::assertSame(503, $response->getStatusCode());
        self::assertSame('maintenance page', $response->getContent());
    }

    public function testTheMaintenanceResponseAsksToRetryLaterAndNotToIndexOrCacheIt(): void
    {
        $event = $this->event(self::request('app_home'));

        $this->listener()($event);

        $response = $event->getResponse();
        self::assertInstanceOf(Response::class, $response);
        self::assertSame('300', $response->headers->get('Retry-After'));
        self::assertSame('noindex', $response->headers->get('X-Robots-Tag'));
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    #[DataProvider('reachableRoutes')]
    public function testRoutesNeededDuringTheMaintenanceStayReachable(string $route): void
    {
        $event = $this->event(self::request($route));

        $this->listener()($event);

        self::assertNull($event->getResponse());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function reachableRoutes(): iterable
    {
        yield 'health check' => ['app_health'];
        yield 'sign-in' => ['app_login'];
        yield 'second factor' => ['app_two_factor_check'];
        yield 'logout' => ['app_logout'];
        yield 'language switch' => ['app_locale_switch'];
        yield 'cookie choice' => ['app_cookie_preferences_save'];
        yield 'media' => ['app_media_file'];
        yield 'internal route (profiler, error page)' => ['_wdt'];
    }

    #[DataProvider('backgroundRequests')]
    public function testABackgroundRequestGetsAnEmpty503(Request $request): void
    {
        $event = $this->event($request);

        $this->listener()($event);

        self::assertSame(503, $event->getResponse()?->getStatusCode());
        self::assertSame('', $event->getResponse()->getContent());
    }

    /**
     * @return iterable<string, array{Request}>
     */
    public static function backgroundRequests(): iterable
    {
        yield 'form post' => [self::request('app_feedback', Request::METHOD_POST)];
        yield 'XHR' => [self::request('app_home', server: ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'])];
        yield 'Turbo frame' => [self::request('app_home', server: ['HTTP_TURBO_FRAME' => 'content'])];
    }

    public function testASignedInAdministratorPasses(): void
    {
        $this->tokenStorage->setToken($this->token(['ROLE_USER', 'ROLE_ADMIN']));
        $event = $this->event(self::request('app_home', previousSession: true));

        $this->listener()($event);

        self::assertNull($event->getResponse());
    }

    public function testAnAdministratorImpersonatingAnotherUserPasses(): void
    {
        $this->tokenStorage->setToken(new SwitchUserToken(new User(), 'main', ['ROLE_USER'], $this->token(['ROLE_ADMIN'])));
        $event = $this->event(self::request('app_home', previousSession: true));

        $this->listener()($event);

        self::assertNull($event->getResponse());
    }

    /**
     * @param list<string> $roles
     */
    #[DataProvider('blockedAccounts')]
    public function testOtherSignedInAccountsGetTheMaintenancePage(array $roles): void
    {
        $this->tokenStorage->setToken($this->token($roles));
        $event = $this->event(self::request('app_home', previousSession: true));

        $this->listener()($event);

        self::assertSame(503, $event->getResponse()?->getStatusCode());
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function blockedAccounts(): iterable
    {
        yield 'participant' => [['ROLE_USER', 'ROLE_PARTICIPANT']];
        // A token that waits for the second factor carries no roles yet.
        yield 'waiting for the second factor' => [[]];
    }

    /**
     * Reading the token would start a session (#1570), so without a session cookie the token is not looked at.
     */
    public function testWithoutAPreviousSessionEvenAnAdministratorTokenIsIgnored(): void
    {
        $this->tokenStorage->setToken($this->token(['ROLE_ADMIN']));
        $event = $this->event(self::request('app_home'));

        $this->listener()($event);

        self::assertSame(503, $event->getResponse()?->getStatusCode());
    }

    /** A stateless route must not use the session (#2452), so even an administrator's token is not looked at. */
    public function testOnAStatelessRouteTheTokenIsNotRead(): void
    {
        $tokenStorage = $this->createMock(TokenStorageInterface::class);
        $tokenStorage->expects(self::never())->method('getToken');
        $request = self::request('app_monitoring_csp_report', Request::METHOD_POST, previousSession: true);
        $request->attributes->set('_stateless', true);
        $event = $this->event($request);
        $mode = new MaintenanceMode($this->flagFile);
        $mode->enable();

        new MaintenanceModeListener($mode, $tokenStorage, new Environment(new ArrayLoader()))($event);

        self::assertSame(503, $event->getResponse()?->getStatusCode());
        self::assertSame('', $event->getResponse()->getContent());
    }

    public function testInTheReadOnlyModeAnAdministratorStillReads(): void
    {
        $this->tokenStorage->setToken($this->token(['ROLE_ADMIN']));
        $event = $this->event(self::request('app_home', previousSession: true));

        $this->listener(readOnly: true)($event);

        self::assertNull($event->getResponse());
    }

    public function testInTheReadOnlyModeAChangeOfAnAdministratorIsRefusedWithAPageBackToItsOrigin(): void
    {
        $this->tokenStorage->setToken($this->token(['ROLE_ADMIN']));
        $event = $this->event(self::request('app_admin_dashboard', Request::METHOD_POST, ['HTTP_REFERER' => 'http://localhost/admin/user/7/edit'], previousSession: true));

        $this->listener(readOnly: true)($event);

        self::assertSame(503, $event->getResponse()?->getStatusCode());
        self::assertSame('read-only page, back to http://localhost/admin/user/7/edit', $event->getResponse()->getContent());
        self::assertSame((string) MaintenanceMode::RETRY_AFTER_SECONDS, $event->getResponse()->headers->get('Retry-After'));
    }

    public function testAForeignRefererIsNoWayBack(): void
    {
        $this->tokenStorage->setToken($this->token(['ROLE_ADMIN']));
        $event = $this->event(self::request('app_admin_dashboard', Request::METHOD_POST, ['HTTP_REFERER' => 'https://example.org/admin'], previousSession: true));

        $this->listener(readOnly: true)($event);

        self::assertSame('read-only page, back to /', $event->getResponse()?->getContent());
    }

    public function testInTheReadOnlyModeABackgroundChangeOfAnAdministratorGetsAnEmpty503(): void
    {
        $this->tokenStorage->setToken($this->token(['ROLE_ADMIN']));
        $event = $this->event(self::request('ux_live_component', Request::METHOD_POST, ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'], previousSession: true));

        $this->listener(readOnly: true)($event);

        self::assertSame(503, $event->getResponse()?->getStatusCode());
        self::assertSame('', $event->getResponse()->getContent());
    }

    /** Signing in and out must work in the read-only mode too, so an administrator can get in. */
    public function testInTheReadOnlyModeTheSignInStillAcceptsItsForm(): void
    {
        $event = $this->event(self::request('app_login', Request::METHOD_POST));

        $this->listener(readOnly: true)($event);

        self::assertNull($event->getResponse());
    }

    private function listener(bool $enabled = true, bool $readOnly = false): MaintenanceModeListener
    {
        $mode = new MaintenanceMode($this->flagFile);
        if ($readOnly) {
            $mode->enableReadOnly();
        } elseif ($enabled) {
            $mode->enable();
        }

        return new MaintenanceModeListener(
            $mode,
            $this->tokenStorage,
            new Environment(new ArrayLoader([
                '@Shared/maintenance/maintenance.html.twig' => 'maintenance page',
                '@Shared/maintenance/read_only.html.twig' => 'read-only page, back to {{ back_url }}',
            ])),
        );
    }

    /**
     * @param array<string, string> $server
     */
    private static function request(string $route, string $method = Request::METHOD_GET, array $server = [], bool $previousSession = false): Request
    {
        $request = Request::create('/', $method, server: $server);
        $request->attributes->set('_route', $route);
        if ($previousSession) {
            $session = new Session(new MockArraySessionStorage());
            $request->setSession($session);
            $request->cookies->set($session->getName(), 'session-id');
        }

        return $request;
    }

    private function event(Request $request, int $type = HttpKernelInterface::MAIN_REQUEST): RequestEvent
    {
        return new RequestEvent($this->createStub(HttpKernelInterface::class), $request, $type);
    }

    /**
     * @param list<string> $roles
     */
    private function token(array $roles): TokenInterface
    {
        return new UsernamePasswordToken(new User(), 'main', $roles);
    }
}
