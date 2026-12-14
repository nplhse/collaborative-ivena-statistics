<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Functional\Controller\Indications;

use App\Allocation\Infrastructure\Factory\IndicationNormalizedFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\Tests\Support\Security\InteractsWithAuthenticatedUser;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * The page of both indication tabs (#1348). Sorting and search are tested in IndicationListQueryTest, the columns in
 * ListIndicationsDataTableTest.
 */
#[ResetDatabase]
final class ListIndicationsControllerTest extends WebTestCase
{
    use InteractsWithAuthenticatedUser;
    use Factories;

    #[DataProvider('tabProvider')]
    public function testTheTabListsItsIndications(string $type, int $userColumn): void
    {
        $client = $this->createClientAsAreaUser();
        $factory = 'raw' === $type ? IndicationRawFactory::class : IndicationNormalizedFactory::class;
        $factory::createSequence([['code' => 232, 'name' => 'Test Indication'], ['code' => 233, 'name' => 'Other Indication']]);

        $crawler = $client->request(Request::METHOD_GET, '/explore/indication?type='.$type);

        self::assertResponseIsSuccessful();
        self::assertPageTitleContains('Listing Indications');
        self::assertSelectorTextContains('h2', 'Listing Indications');
        self::assertSelectorTextContains('table.table thead th:nth-child(1)', 'Code');
        self::assertSelectorTextContains('table.table thead th:nth-child(2)', 'Name');
        self::assertSelectorTextContains('#result-count', 'Showing 1-2 of 2 results.');
        $cells = $crawler->filter('table.table tbody tr')->first()->filter('td');
        self::assertSame(
            ['232', 'Test Indication', 'area-user'],
            [trim($cells->eq(0)->filter('.data-table-cell__value')->text()), trim($cells->eq(1)->filter('.data-table-cell__value')->text()), trim($cells->eq($userColumn)->filter('.data-table-cell__value')->text())],
        );
    }

    /**
     * @return array<string, array{type: string, userColumn: int}>
     */
    public static function tabProvider(): array
    {
        return [
            'normalized' => ['type' => 'normalized', 'userColumn' => 3],
            'raw' => ['type' => 'raw', 'userColumn' => 5],
        ];
    }

    public function testTheNormalizedTabLinksToTheTopList(): void
    {
        $client = $this->createClientAsAreaUser();

        $crawler = $client->request(Request::METHOD_GET, '/explore/indication');

        self::assertSame('/statistics/top-lists/top_diagnoses', $crawler->filter('[data-testid="catalog-top-list-action"]')->attr('href'));
    }

    public function testTheSortReachesTheTable(): void
    {
        $client = $this->createClientAsAreaUser();
        IndicationNormalizedFactory::createSequence([['name' => 'ABC'], ['name' => 'XYZ']]);

        $crawler = $client->request(Request::METHOD_GET, '/explore/indication?sortBy=name&orderBy=desc');

        self::assertResponseIsSuccessful();
        self::assertSame('XYZ', trim($crawler->filter('table.table tbody tr')->first()->filter('td')->eq(1)->filter('.data-table-cell__value')->text()));
    }

    public function testTableCanBePaginated(): void
    {
        $client = $this->createClientAsAreaUser();
        IndicationNormalizedFactory::createMany(26);

        $crawler = $client->request(Request::METHOD_GET, '/explore/indication?page=2');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('table.table tbody tr'));
        self::assertSelectorTextContains('#result-count', 'Showing 26-26 of 26 results.');
    }
}
