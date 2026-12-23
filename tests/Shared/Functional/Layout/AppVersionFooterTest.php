<?php

declare(strict_types=1);

namespace App\Tests\Shared\Functional\Layout;

use App\Kernel;
use App\Tests\Support\Foundry\DatabaseWebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpFoundation\Request;

/**
 * The meta line of the public footer: copyright years from the clock, the version and the optional hoster credit.
 *
 * Translations of the labels: `make lint-trans`.
 */
final class AppVersionFooterTest extends DatabaseWebTestCase
{
    use ClockSensitiveTrait;

    public function testPublicLayoutShowsCopyrightVersionAndHoster(): void
    {
        self::mockTime('2031-06-15 12:00:00');
        $client = self::createClient();

        $client->request(Request::METHOD_GET, '/login');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('[data-testid="footer-meta-copyright"]', '© 2025–2031', 'the end year comes from the clock (ADR 021)');
        self::assertSelectorTextContains('[data-testid="footer-meta-version"]', Kernel::APP_VERSION);
        self::assertSelectorTextContains('[data-testid="print-meta"]', Kernel::APP_VERSION);
        self::assertSelectorExists('[data-testid="footer-meta-hoster"]', 'the credit is on by default');
    }

    public function testTheMetaLineLinksToTheRepositoryAndTheHoster(): void
    {
        $client = self::createClient();

        $crawler = $client->request(Request::METHOD_GET, '/login');

        self::assertSame('https://github.com/nplhse/collaborative-ivena-statistics', $crawler->filter('[data-testid="footer-meta-repository"]')->attr('href'));
        self::assertSame('https://uberspace.de', $crawler->filter('[data-testid="footer-meta-hoster"] a')->attr('href'));
    }

    public function testCopyrightShowsOneYearInTheStartYear(): void
    {
        self::mockTime('2025-06-15 12:00:00');
        $client = self::createClient();

        $client->request(Request::METHOD_GET, '/login');

        self::assertSelectorTextSame('[data-testid="footer-meta-copyright"]', '© 2025');
    }

    public function testUberspaceCreditIsLeftOutWhenTurnedOff(): void
    {
        $_SERVER['APP_UBERSPACE_CREDIT'] = $_ENV['APP_UBERSPACE_CREDIT'] = 'false';
        $client = self::createClient();

        $client->request(Request::METHOD_GET, '/login');

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-testid="footer-meta-hoster"]');
        self::assertSelectorTextNotContains('footer', 'Uberspace');
        self::assertSelectorExists('[data-testid="footer-meta-version"]');
    }

    #[\Override]
    protected function tearDown(): void
    {
        unset($_SERVER['APP_UBERSPACE_CREDIT'], $_ENV['APP_UBERSPACE_CREDIT']);

        parent::tearDown();
    }
}
