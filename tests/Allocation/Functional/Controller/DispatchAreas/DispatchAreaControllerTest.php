<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Functional\Controller\DispatchAreas;

use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Tests\Support\Security\InteractsWithAuthenticatedUser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

#[ResetDatabase]
final class DispatchAreaControllerTest extends WebTestCase
{
    use InteractsWithAuthenticatedUser;
    use Factories;

    public function testTableWithResultsIsShown(): void
    {
        // Arrange
        $client = $this->createClientAsAreaUser();
        StateFactory::createOne(['name' => 'Hessen']);
        DispatchAreaFactory::createOne(['name' => 'Alpha Area']);
        DispatchAreaFactory::createOne(['name' => 'Zulu Area']);

        // Act
        $crawler = $client->request(Request::METHOD_GET, '/explore/dispatch_area');

        // Assert
        self::assertResponseIsSuccessful();
        self::assertPageTitleContains('Dispatch areas');
        self::assertSelectorTextContains('h2', 'Dispatch areas');

        // Check for the table structure
        self::assertSelectorExists('table.table tbody');
        self::assertSelectorTextContains('table.table thead th:nth-child(1)', 'Name');
        self::assertSelectorTextContains('table.table thead th:nth-child(2)', 'State');

        // Check for table contents
        $rows = $crawler->filter('table.table tbody tr');
        self::assertCount(2, $rows);
        self::assertSelectorTextContains('#result-count', 'Showing 1-2 of 2 results.');

        $nameRowText = $rows->eq(0)->filter('td')->eq(0)->filter('.data-table-cell__value')->text();
        self::assertSame('Alpha Area', trim($nameRowText));

        $stateRow = $rows->eq(0)->filter('td')->eq(1)->filter('.data-table-cell__value')->text();
        self::assertSame('Hessen', trim($stateRow));

        $userRow = $rows->eq(0)->filter('td')->eq(3)->filter('.data-table-cell__value')->text();
        self::assertSame('area-user', trim($userRow));
    }

    public function testFilterDrawerRendersTriggerAndFooter(): void
    {
        $client = $this->createClientAsParticipant();
        StateFactory::createOne();
        DispatchAreaFactory::createOne();

        $client->request(Request::METHOD_GET, '/explore/dispatch_area?search=nord&sortBy=name&orderBy=desc&page=2');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="area-filters-drawer-trigger"]');
        self::assertSelectorExists('[data-testid="area-filters-drawer"]');
        self::assertSelectorExists('#area-filters .offcanvas-footer');
        self::assertSelectorExists('[data-testid="area-filters-cancel"]');
        self::assertSelectorExists('[data-testid="area-filters-apply"]');
        self::assertSelectorExists('[data-testid="area-filters-reset"]');
        self::assertSelectorExists('#area-filter-form input[type="hidden"][name="search"][value="nord"]');
        self::assertSelectorExists('#area-filter-form input[type="hidden"][name="sortBy"][value="name"]');
        self::assertSelectorExists('#area-filter-form input[type="hidden"][name="orderBy"][value="desc"]');
        self::assertSelectorNotExists('#area-filter-form input[type="hidden"][name="page"]');
    }
}
