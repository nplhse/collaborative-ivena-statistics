<?php

declare(strict_types=1);

namespace App\Tests\Shared\Functional\Layout;

use App\Tests\Support\Foundry\DatabaseWebTestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * The demo banner (ADR 023) appears only when app_demo_mode is on, which only the demo environment sets.
 *
 * The text of the banner: Integration/Demo/DemoBannerTemplateTest.
 */
final class DemoBannerTest extends DatabaseWebTestCase
{
    public function testLayoutHasNoDemoBannerOutsideTheDemoEnvironment(): void
    {
        $client = self::createClient();

        $client->request(Request::METHOD_GET, '/login');

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('#demo-environment-banner');
        self::assertSelectorTextNotContains('title', 'Demo ·');
    }
}
