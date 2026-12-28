<?php

declare(strict_types=1);

namespace App\Tests\Shared\Functional\Layout;

use App\Tests\Support\Foundry\DatabaseWebTestCase;
use Symfony\Component\HttpFoundation\Request;

/** The name of the installation that heads a printout (#3161). */
final class PrintHeaderTest extends DatabaseWebTestCase
{
    public function testAPrintoutNamesTheInstallationAndTheScreenDoesNot(): void
    {
        $_SERVER['APP_TITLE'] = $_ENV['APP_TITLE'] = 'Statistics of the Example Region';
        $client = self::createClient();

        $crawler = $client->request(Request::METHOD_GET, '/login');

        self::assertSelectorTextSame('[data-testid="print-header"]', 'Statistics of the Example Region');
        self::assertStringContainsString('d-none d-print-block', (string) $crawler->filter('[data-testid="print-header"]')->attr('class'));
    }

    #[\Override]
    protected function tearDown(): void
    {
        unset($_SERVER['APP_TITLE'], $_ENV['APP_TITLE']);

        parent::tearDown();
    }
}
