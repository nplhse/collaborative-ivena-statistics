<?php

declare(strict_types=1);

namespace App\Tests\Shared\Functional\Layout;

use App\Tests\Support\Foundry\DatabaseWebTestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * The structure every page gets from the base layout: a skip link, one main element and an application name that is
 * no heading (#2999).
 */
final class PageStructureTest extends DatabaseWebTestCase
{
    public function testTheSkipLinkForScreenReadersComesFirstAndLeadsToTheOnlyMainElement(): void
    {
        $client = self::createClient();

        $crawler = $client->request(Request::METHOD_GET, '/login');

        self::assertResponseIsSuccessful();
        $skipLink = $crawler->filter('body a, body button')->first();
        self::assertSame('#main-content', $skipLink->attr('href'));
        self::assertSame('visually-hidden', $skipLink->attr('class'));
        self::assertSame('-1', $skipLink->attr('tabindex'), 'an invisible link must not be a tab stop');
        self::assertCount(1, $crawler->filter('main'));
        self::assertSame('main-content', $crawler->filter('main')->attr('id'));
        self::assertCount(0, $crawler->filter('h1 .navbar-brand, h1.navbar-brand'));
        self::assertSelectorExists('.navbar-brand a[href="/"]');
    }
}
