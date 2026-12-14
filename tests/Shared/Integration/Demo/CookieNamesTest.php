<?php

declare(strict_types=1);

namespace App\Tests\Shared\Integration\Demo;

use App\Analytics\Infrastructure\Http\AnalyticsCookieManager;
use App\Shared\Infrastructure\Consent\CookieConsentService;
use App\Shared\Infrastructure\Locale\LocaleCookieManager;
use App\Shared\Infrastructure\Repository\CookieConsentRepository;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Cookie names of the application (ADR 023): unchanged outside the demo environment, prefixed with
 * app.cookie_prefix ("demo_") in it, so a secure dev cookie on the same host cannot block the demo.
 */
final class CookieNamesTest extends KernelTestCase
{
    public function testDefaultCookieNamesStayUnchanged(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        self::assertSame('', $container->getParameter('app.cookie_prefix'));
        self::assertSame('consent_subject_id', $container->get(CookieConsentService::class)->subjectCookieName());
        self::assertSame('APP_LOCALE', $container->get(LocaleCookieManager::class)->cookieName());
        self::assertSame(
            ['analytics_session', 'analytics_visitor'],
            $this->analyticsCookieNames($container->get(AnalyticsCookieManager::class)),
        );
    }

    public function testPrefixIsAddedToTheConsentCookieName(): void
    {
        $consent = $this->prefixedConsentService();

        $name = $consent->subjectCookieName();

        self::assertSame('demo_consent_subject_id', $name);
    }

    public function testThePrefixedConsentCookieIsBuilt(): void
    {
        $consent = $this->prefixedConsentService();

        $cookie = $consent->buildSubjectCookieForSubjectId(Request::create('/'), 'subject');

        self::assertSame('demo_consent_subject_id', $cookie->getName());
    }

    /** The locale and analytics cookies with the prefix: LocaleCookieManagerTest, AnalyticsCookieManagerTest (unit). */
    private function prefixedConsentService(): CookieConsentService
    {
        self::bootKernel();
        $container = self::getContainer();

        return new CookieConsentService($container->get(CookieConsentRepository::class), $container->get(ClockInterface::class), 'demo_');
    }

    /** @return list<string> */
    private function analyticsCookieNames(AnalyticsCookieManager $manager): array
    {
        $response = new Response();
        $manager->applyCookies(Request::create('/'), $response, true);

        $names = array_map(static fn (Cookie $cookie): string => $cookie->getName(), $response->headers->getCookies());
        sort($names);

        return $names;
    }
}
