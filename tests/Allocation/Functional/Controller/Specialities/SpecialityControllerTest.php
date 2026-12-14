<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Functional\Controller\Specialities;

use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Tests\Support\Security\InteractsWithAuthenticatedUser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

#[ResetDatabase]
final class SpecialityControllerTest extends WebTestCase
{
    use InteractsWithAuthenticatedUser;
    use Factories;

    public function testTableWithResultsIsShown(): void
    {
        // Arrange
        $client = $this->createClientAsAreaUser();
        SpecialityFactory::createOne(['name' => 'Innere Medizin']);
        SpecialityFactory::createOne(['name' => 'Zulu']);

        // Act
        $crawler = $client->request(Request::METHOD_GET, '/explore/speciality');

        // Assert
        self::assertResponseIsSuccessful();
        self::assertPageTitleContains('Specialities');
        self::assertSelectorTextContains('h2', 'Specialities');

        // Check for the table structure
        self::assertSelectorExists('table.table tbody');
        self::assertSelectorTextContains('table.table thead th:nth-child(1)', 'Name');
        self::assertSelectorTextContains('table.table thead th:nth-child(2)', 'Last changed at');

        // Check for table contents
        $rows = $crawler->filter('table.table tbody tr');
        self::assertCount(2, $rows);
        self::assertSelectorTextContains('#result-count', 'Showing 1-2 of 2 results.');

        $nameRowText = $rows->eq(0)->filter('td')->eq(0)->filter('.data-table-cell__value')->text();
        self::assertSame('Innere Medizin', trim($nameRowText));

        $userRow = $rows->eq(0)->filter('td')->eq(2)->filter('.data-table-cell__value')->text();
        self::assertSame('area-user', trim($userRow));
    }
}
