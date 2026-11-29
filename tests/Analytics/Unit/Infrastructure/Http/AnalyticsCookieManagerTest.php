<?php

declare(strict_types=1);

namespace App\Tests\Analytics\Unit\Infrastructure\Http;

use App\Analytics\Infrastructure\Http\AnalyticsCookieManager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class AnalyticsCookieManagerTest extends TestCase
{
    public function testConsentSetsAVisitorCookieForOneYearAndASessionCookie(): void
    {
        $manager = new AnalyticsCookieManager(new MockClock('2026-05-15 10:00:00 UTC'));
        $response = new Response();

        $manager->applyCookies(Request::create('/'), $response, true);

        $cookies = $this->cookiesByName($response);
        self::assertSame(['analytics_session', 'analytics_visitor'], array_keys($cookies));
        self::assertSame(new \DateTimeImmutable('2027-05-15 10:00:00 UTC')->getTimestamp(), $cookies['analytics_visitor']->getExpiresTime());
        self::assertSame(0, $cookies['analytics_session']->getExpiresTime());
    }

    public function testThePrefixIsAddedToBothCookies(): void
    {
        $manager = new AnalyticsCookieManager(new MockClock('2026-05-15 10:00:00 UTC'), 'demo_');
        $response = new Response();

        $manager->applyCookies(Request::create('/'), $response, true);

        self::assertSame(['demo_analytics_session', 'demo_analytics_visitor'], array_keys($this->cookiesByName($response)));
    }

    public function testConsentKeepsTheKeysOfExistingCookies(): void
    {
        $manager = new AnalyticsCookieManager(new MockClock('2026-05-15 10:00:00 UTC'), 'demo_');
        $request = Request::create('/', cookies: ['demo_analytics_visitor' => 'visitor-1', 'demo_analytics_session' => 'session-1']);

        $keys = $manager->resolveKeys($request, true);

        self::assertSame(['visitorKey' => 'visitor-1', 'sessionKey' => 'session-1', 'setVisitor' => null, 'setSession' => null], $keys);
    }

    public function testWithdrawnConsentClearsExistingAnalyticsCookies(): void
    {
        $manager = new AnalyticsCookieManager(new MockClock('2026-05-15 10:00:00 UTC'));
        $request = Request::create('/', cookies: ['analytics_visitor' => 'visitor-1']);
        $response = new Response();

        $manager->applyCookies($request, $response, false);

        $cookies = $this->cookiesByName($response);
        self::assertSame(['analytics_visitor'], array_keys($cookies));
        self::assertTrue($cookies['analytics_visitor']->isCleared());
    }

    /**
     * @return array<string, Cookie>
     */
    private function cookiesByName(Response $response): array
    {
        $cookies = [];
        foreach ($response->headers->getCookies() as $cookie) {
            $cookies[$cookie->getName()] = $cookie;
        }
        ksort($cookies);

        return $cookies;
    }
}
