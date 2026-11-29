<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Functional\Controller\SecondaryTransports;

use App\Allocation\Infrastructure\Factory\SecondaryTransportFactory;
use App\Tests\Support\Security\InteractsWithAuthenticatedUser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

#[ResetDatabase]
final class ListSecondaryTransportsControllerTest extends WebTestCase
{
    use InteractsWithAuthenticatedUser;
    use Factories;

    public function testTableWithResultsIsShown(): void
    {
        $client = $this->createClientAsAreaUser();
        SecondaryTransportFactory::createOne(['name' => 'Kapazitätsengpass']);
        SecondaryTransportFactory::createOne(['name' => 'Zulu']);

        $crawler = $client->request(Request::METHOD_GET, '/explore/secondary_transport');

        self::assertResponseIsSuccessful();
        self::assertPageTitleContains('Secondary Transports');
        self::assertSelectorTextContains('h2', 'Secondary Transports');
        self::assertSelectorExists('table.table tbody');
        self::assertSelectorTextContains('table.table thead th:nth-child(1)', 'Name');
        self::assertSelectorTextContains('table.table thead th:nth-child(2)', 'Last changed at');

        $rows = $crawler->filter('table.table tbody tr');
        self::assertCount(2, $rows);
        self::assertSelectorTextContains('#result-count', 'Showing 1-2 of 2 results.');

        self::assertSelectorExists('a[href*="/explore/secondary_transport/"]');

        $topListHref = $crawler->filter('[data-testid="catalog-top-list-action"]')->attr('href');
        self::assertNotNull($topListHref);
        self::assertSame('/statistics/top-lists/top_secondary_transports', $topListHref);
    }
}
