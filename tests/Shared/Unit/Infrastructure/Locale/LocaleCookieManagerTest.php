<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\Infrastructure\Locale;

use App\Shared\Infrastructure\Locale\LocaleCookieManager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Request;

/**
 * The cookie prefix of the demo environment (ADR 023) applies to the locale cookie.
 */
final class LocaleCookieManagerTest extends TestCase
{
    public function testThePrefixIsAddedToTheBuiltCookie(): void
    {
        $manager = new LocaleCookieManager(new MockClock('2026-05-15 10:00:00 UTC'), 'demo_');

        $cookie = $manager->buildCookie(Request::create('/'), 'de');

        self::assertSame('demo_APP_LOCALE', $cookie->getName());
    }

    public function testOnlyThePrefixedCookieIsRead(): void
    {
        $manager = new LocaleCookieManager(new MockClock('2026-05-15 10:00:00 UTC'), 'demo_');
        $request = Request::create('/', cookies: ['demo_APP_LOCALE' => 'de', 'APP_LOCALE' => 'en']);

        $locale = $manager->readFromRequest($request);

        self::assertSame('de', $locale);
    }
}
