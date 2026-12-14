<?php

declare(strict_types=1);

namespace App\Analytics\Infrastructure\Http;

use App\User\Domain\Security\UserRole;
use Symfony\Component\HttpFoundation\Request;

/**
 * Decisions of the analytics request tracking that only read the request: which requests are not tracked at all, and
 * which header marks a request as a Turbo frame or a background request (#1348).
 */
final class AnalyticsRequestClassification
{
    /** @var list<string> */
    private const array SKIP_ROUTE_PREFIXES = [
        'app_admin_',
        '_wdt',
        '_profiler',
        '_fragment',
        'app_cookie_',
        // Notification polling (ADR 016): frequent background requests, not page views.
        'app_notification_poll',
        // Sentry tunnel and CSP reports (#974): requests of the monitoring, not page views.
        'app_monitoring_',
    ];

    /** @var list<string> */
    private const array SKIP_PATH_PREFIXES = [
        '/admin/',
        '/_wdt',
        '/_profiler',
        '/assets/',
        '/build/',
        '/bundles/',
    ];

    /** @var list<string> */
    private const array PURPOSE_HEADERS = ['Sec-Purpose', 'Purpose', 'X-Sec-Purpose', 'X-Purpose'];

    public static function isSkipped(Request $request): bool
    {
        // Stateless routes (for example the public update check of the data preparation tool) need no
        // session or consent cookie, so they are not tracked.
        if (true === $request->attributes->get('_stateless')) {
            return true;
        }

        $route = $request->attributes->get('_route');
        if (\is_string($route) && array_any(self::SKIP_ROUTE_PREFIXES, static fn (string $prefix): bool => str_starts_with($route, $prefix))) {
            return true;
        }

        $path = $request->getPathInfo();

        return '/admin' === $path
            || array_any(self::SKIP_PATH_PREFIXES, static fn (string $prefix): bool => str_starts_with($path, $prefix));
    }

    public static function isFrameRequest(Request $request): bool
    {
        return $request->headers->has('Turbo-Frame');
    }

    /**
     * XHR/fetch calls and browser or Turbo prefetches are no page views.
     */
    public static function isBackgroundRequest(Request $request): bool
    {
        if ($request->isXmlHttpRequest()) {
            return true;
        }

        return array_any(self::PURPOSE_HEADERS, static fn (string $header): bool => str_contains(strtolower((string) $request->headers->get($header)), 'prefetch'));
    }

    /**
     * @param array<string> $roles
     */
    public static function primaryRole(array $roles): string
    {
        foreach ([UserRole::ADMIN, UserRole::PARTICIPANT, UserRole::USER] as $preferred) {
            if (\in_array($preferred, $roles, true)) {
                return $preferred;
            }
        }

        return $roles[0] ?? UserRole::USER;
    }
}
