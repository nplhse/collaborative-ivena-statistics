<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Functional\Controller\Assignments;

use App\Allocation\Infrastructure\Factory\AssignmentFactory;
use App\Tests\Support\Security\InteractsWithAuthenticatedUser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

#[ResetDatabase]
final class ListAssignmentsControllerTest extends WebTestCase
{
    use InteractsWithAuthenticatedUser;
    use Factories;

    public function testTheTableShowsTheAssignmentsSortedByTheRequestedColumn(): void
    {
        $client = $this->createClientAsAreaUser();
        AssignmentFactory::createOne(['name' => 'Test Assignment']);
        AssignmentFactory::createOne(['name' => 'Other Assignment']);

        $crawler = $client->request(Request::METHOD_GET, '/explore/assignment?sortBy=name&orderBy=desc');

        self::assertResponseIsSuccessful();
        self::assertPageTitleContains('Assignment types');
        self::assertSelectorTextContains('h2', 'Assignment types');
        self::assertSelectorTextContains('table.table thead th:nth-child(1)', 'Name');
        self::assertSelectorTextContains('table.table thead th:nth-child(2)', 'Last changed at');
        self::assertSelectorTextContains('#result-count', 'Showing 1-2 of 2 results.');
        $firstRow = $crawler->filter('table.table tbody tr')->eq(0)->filter('td');
        self::assertSame('Test Assignment', trim($firstRow->eq(0)->filter('.data-table-cell__value')->text()));
        self::assertSame('area-user', trim($firstRow->eq(2)->filter('.data-table-cell__value')->text()));
    }
}
