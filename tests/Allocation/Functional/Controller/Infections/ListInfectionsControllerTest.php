<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Functional\Controller\Infections;

use App\Allocation\Infrastructure\Factory\InfectionFactory;
use App\Tests\Support\Security\InteractsWithAuthenticatedUser;
use Doctrine\Bundle\DoctrineBundle\DataCollector\DoctrineDataCollector;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;

use function Zenstruck\Foundry\Persistence\flush_after;

#[ResetDatabase]
final class ListInfectionsControllerTest extends WebTestCase
{
    use InteractsWithAuthenticatedUser;

    public function testTableWithResultsIsShown(): void
    {
        // Arrange
        $client = $this->createClientAsAreaUser();
        InfectionFactory::createOne(['name' => 'Test Infection']);
        InfectionFactory::createOne(['name' => 'Zulu']);

        // Act
        $crawler = $client->request(Request::METHOD_GET, '/explore/infection');

        // Assert
        self::assertResponseIsSuccessful();
        self::assertPageTitleContains('Infections');
        self::assertSelectorTextContains('h1', 'Infections');

        // Check for the table structure
        self::assertSelectorExists('table.table tbody');
        self::assertSelectorTextContains('table.table thead th:nth-child(1)', 'Name');
        self::assertSelectorTextContains('table.table thead th:nth-child(2)', 'Last changed at');

        // Check for table contents
        $rows = $crawler->filter('table.table tbody tr');
        self::assertCount(2, $rows);
        self::assertSelectorTextContains('#result-count', 'Showing 1-2 of 2 results.');

        $nameRowText = $rows->eq(0)->filter('td')->eq(0)->filter('.data-table-cell__value')->text();
        self::assertSame('Test Infection', trim($nameRowText));

        $userRow = $rows->eq(0)->filter('td')->eq(2)->filter('.data-table-cell__value')->text();
        self::assertSame('area-user', trim($userRow));
    }

    public function testPaginationLinksKeepFiltersAndSortResetsThePage(): void
    {
        $client = $this->createClientAsAreaUser();
        flush_after(static fn () => InfectionFactory::createMany(30, ['name' => 'Alpha Infection']));

        $crawler = $client->request(
            Request::METHOD_GET,
            '/explore/infection?search=Alpha&sortBy=name&orderBy=desc&limit=25&page=2',
        );

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#result-count', 'Showing 26-30 of 30 results.');
        self::assertGreaterThan(0, $crawler->filter('.pagination a.page-link')->count());

        $linksMissingTheView = array_filter(
            $crawler->filter('.pagination a.page-link')->extract(['href']),
            static fn (string $href): bool => !str_contains($href, 'search=Alpha') || !str_contains($href, 'sortBy=name') || !str_contains($href, 'orderBy=desc') || !str_contains($href, 'limit=25'),
        );
        self::assertSame([], $linksMissingTheView);

        $sortHref = $crawler->filter('table.table thead a')->first()->attr('href');
        self::assertIsString($sortHref);
        self::assertStringNotContainsString('page=', $sortHref);
        self::assertStringContainsString('search=Alpha', $sortHref);

        $pageSizeHref = $crawler->filter('a[href*="limit=50"]')->first()->attr('href');
        self::assertIsString($pageSizeHref);
        self::assertStringContainsString('page=1', $pageSizeHref);
        self::assertStringContainsString('search=Alpha', $pageSizeHref);
    }

    #[DataProvider('emptyPageProvider')]
    public function testAnEmptyResultStaysOnTheList(string $query, string $resultCount): void
    {
        $client = $this->createClientAsAreaUser();
        InfectionFactory::createMany(5, ['name' => 'Known Infection']);

        $client->request(Request::METHOD_GET, '/explore/infection?'.$query);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#result-count', $resultCount);
    }

    /**
     * @return array<string, array{query: string, resultCount: string}>
     */
    public static function emptyPageProvider(): array
    {
        return [
            'a search without match' => ['query' => 'search=missing-infection', 'resultCount' => 'Showing 0-0 of 0 results.'],
            'a page after the last one' => ['query' => 'page=9', 'resultCount' => 'Showing 0-0 of 5 results.'],
        ];
    }

    public function testInvalidPageFallsBackToTheFirstPage(): void
    {
        // #2874: invalid list parameters are dropped silently.
        $client = $this->createClientAsAreaUser();

        $client->request(Request::METHOD_GET, '/explore/infection?page=0');

        self::assertResponseIsSuccessful();
    }

    public function testNumberedListRunsOneCountAndOneDataQuery(): void
    {
        $client = $this->createClientAsAreaUser();
        flush_after(static fn () => InfectionFactory::createMany(30, ['name' => 'Counted Infection']));

        $client->enableProfiler();
        $client->request(Request::METHOD_GET, '/explore/infection?page=2&limit=25');
        self::assertResponseIsSuccessful();

        $profile = $client->getProfile();
        self::assertNotNull($profile);
        $collector = $profile->getCollector('db');
        self::assertInstanceOf(DoctrineDataCollector::class, $collector);

        $infectionSql = $this->infectionSql($collector);

        $countQueries = array_values(array_filter(
            $infectionSql,
            static fn (string $sql): bool => str_contains(strtoupper($sql), 'COUNT('),
        ));
        $dataQueries = array_values(array_filter(
            $infectionSql,
            static fn (string $sql): bool => !str_contains(strtoupper($sql), 'COUNT(') && str_contains(strtoupper($sql), 'LIMIT'),
        ));

        self::assertCount(1, $countQueries);
        self::assertCount(1, $dataQueries);
    }

    /**
     * @return list<string> the SQL of every query that reads infections
     */
    private function infectionSql(DoctrineDataCollector $collector): array
    {
        $sql = [];
        foreach ($collector->getQueries() as $queries) {
            foreach (\is_array($queries) ? $queries : [] as $query) {
                if (\is_array($query) && \is_string($query['sql'] ?? null) && str_contains(strtolower($query['sql']), 'infection')) {
                    $sql[] = $query['sql'];
                }
            }
        }

        return $sql;
    }
}
