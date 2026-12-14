<?php

declare(strict_types=1);

namespace App\Tests\Analytics\Unit\Infrastructure\Http;

use App\Analytics\Infrastructure\Http\AnalyticsRequestClassification;
use App\User\Domain\Security\UserRole;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class AnalyticsRequestClassificationTest extends TestCase
{
    /**
     * @param array<string, mixed> $attributes
     */
    #[DataProvider('provideSkippedRequests')]
    public function testIsSkipped(string $path, array $attributes, bool $expected): void
    {
        $request = Request::create($path);
        $request->attributes->add($attributes);

        $skipped = AnalyticsRequestClassification::isSkipped($request);

        self::assertSame($expected, $skipped);
    }

    /**
     * @return iterable<string, array{0: string, 1: array<string, mixed>, 2: bool}>
     */
    public static function provideSkippedRequests(): iterable
    {
        yield 'page' => ['/', ['_route' => 'app_default'], false];
        yield 'page without route' => ['/statistics', [], false];
        yield 'stateless route' => ['/tools/data-prep/version', ['_route' => 'app_tool_version', '_stateless' => true], true];
        yield 'stateless flag not true' => ['/', ['_route' => 'app_default', '_stateless' => false], false];
        yield 'admin route' => ['/somewhere', ['_route' => 'app_admin_dashboard'], true];
        yield 'web debug toolbar route' => ['/somewhere', ['_route' => '_wdt'], true];
        yield 'profiler route' => ['/somewhere', ['_route' => '_profiler_home'], true];
        yield 'fragment route' => ['/somewhere', ['_route' => '_fragment'], true];
        yield 'cookie route' => ['/somewhere', ['_route' => 'app_cookie_banner'], true];
        yield 'notification polling route' => ['/somewhere', ['_route' => 'app_notification_poll'], true];
        yield 'Sentry tunnel route' => ['/monitoring/tunnel', ['_route' => 'app_monitoring_tunnel'], true];
        yield 'route that only contains a prefix' => ['/somewhere', ['_route' => 'app_stats_admin_cookie'], false];
        yield 'admin path' => ['/admin', [], true];
        yield 'admin sub path' => ['/admin/operations', [], true];
        yield 'path that starts like admin' => ['/administration', [], false];
        yield 'web debug toolbar path' => ['/_wdt/abc123', [], true];
        yield 'profiler path' => ['/_profiler/abc123', [], true];
        yield 'asset path' => ['/assets/app.js', [], true];
        yield 'build path' => ['/build/app.css', [], true];
        yield 'bundle path' => ['/bundles/easyadmin/app.css', [], true];
    }

    /**
     * @param array<string, string> $server
     */
    #[DataProvider('provideFrameRequests')]
    public function testIsFrameRequest(array $server, bool $expected): void
    {
        $request = Request::create('/', server: $server);

        $isFrame = AnalyticsRequestClassification::isFrameRequest($request);

        self::assertSame($expected, $isFrame);
    }

    /**
     * @return iterable<string, array{0: array<string, string>, 1: bool}>
     */
    public static function provideFrameRequests(): iterable
    {
        yield 'page' => [[], false];
        yield 'turbo frame' => [['HTTP_TURBO_FRAME' => 'content'], true];
        yield 'empty turbo frame header' => [['HTTP_TURBO_FRAME' => ''], true];
    }

    /**
     * @param array<string, string> $server
     */
    #[DataProvider('provideBackgroundRequests')]
    public function testIsBackgroundRequest(array $server, bool $expected): void
    {
        $request = Request::create('/', server: $server);

        $isBackground = AnalyticsRequestClassification::isBackgroundRequest($request);

        self::assertSame($expected, $isBackground);
    }

    /**
     * @return iterable<string, array{0: array<string, string>, 1: bool}>
     */
    public static function provideBackgroundRequests(): iterable
    {
        yield 'page' => [[], false];
        yield 'xhr' => [['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'], true];
        yield 'browser prefetch' => [['HTTP_SEC_PURPOSE' => 'prefetch;prerender'], true];
        yield 'legacy prefetch' => [['HTTP_PURPOSE' => 'prefetch'], true];
        yield 'turbo prefetch' => [['HTTP_X_SEC_PURPOSE' => 'prefetch'], true];
        yield 'other turbo prefetch header' => [['HTTP_X_PURPOSE' => 'Prefetch'], true];
        yield 'other purpose' => [['HTTP_SEC_PURPOSE' => 'prerender'], false];
    }

    /**
     * @param list<string> $roles
     */
    #[DataProvider('provideRoles')]
    public function testPrimaryRole(array $roles, string $expected): void
    {
        $role = AnalyticsRequestClassification::primaryRole($roles);

        self::assertSame($expected, $role);
    }

    /**
     * @return iterable<string, array{0: list<string>, 1: string}>
     */
    public static function provideRoles(): iterable
    {
        yield 'admin before participant' => [[UserRole::USER, UserRole::PARTICIPANT, UserRole::ADMIN], UserRole::ADMIN];
        yield 'participant before user' => [[UserRole::USER, UserRole::PARTICIPANT], UserRole::PARTICIPANT];
        yield 'user' => [[UserRole::USER], UserRole::USER];
        yield 'other role only' => [['ROLE_CUSTOM'], 'ROLE_CUSTOM'];
        yield 'no role' => [[], UserRole::USER];
    }
}
