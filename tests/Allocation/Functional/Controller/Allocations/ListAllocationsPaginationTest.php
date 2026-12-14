<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Functional\Controller\Allocations;

use App\Allocation\Infrastructure\Factory\AllocationFactory;
use App\Import\Infrastructure\Factory\ImportFactory;
use Symfony\Component\HttpFoundation\Request;

/**
 * The paging links of the list page. Which rows a cursor selects is tested in ListAllocationsQueryPaginationTest (#1348).
 */
final class ListAllocationsPaginationTest extends ListAllocationsControllerTestCase
{
    /**
     * Three allocations of one import, one of another; filtered by the first import, page 2 holds the third row.
     */
    public function testTheNextLinkKeepsTheFiltersAndOpensTheNextPage(): void
    {
        $client = $this->createClientAsAdministrator();
        $this->seedDependencies();
        $import = ImportFactory::createOne(['name' => 'Filtered Import']);
        $newest = AllocationFactory::createOne(['import' => $import, 'arrivalAt' => new \DateTimeImmutable('2026-01-01 12:00:00')]);
        $middle = AllocationFactory::createOne(['import' => $import, 'arrivalAt' => new \DateTimeImmutable('2026-01-01 11:00:00')]);
        $oldest = AllocationFactory::createOne(['import' => $import, 'arrivalAt' => new \DateTimeImmutable('2026-01-01 10:00:00')]);
        AllocationFactory::createOne(['import' => ImportFactory::createOne(['name' => 'Other Import'])]);
        $firstPage = $client->request(Request::METHOD_GET, sprintf('/explore/allocation?limit=2&sortBy=arrivalAt&orderBy=desc&importId=%d', $import->getId()));
        self::assertSame([$newest->getPublicIdString(), $middle->getPublicIdString()], $this->extractAllocationIds($firstPage));
        self::assertSelectorExists('#result-count');
        self::assertSelectorExists('#page-result-count');
        $nextHref = (string) $this->findNextPageHref($firstPage);
        self::assertStringContainsString(sprintf('importId=%d', $import->getId()), $nextHref);

        $secondPage = $client->request(Request::METHOD_GET, $nextHref);

        self::assertResponseIsSuccessful();
        self::assertSame([$oldest->getPublicIdString()], $this->extractAllocationIds($secondPage));
        self::assertNull($this->findNextPageHref($secondPage), 'The last page has no next link.');
    }

    public function testThePreviousLinkLeadsBackToTheFirstPage(): void
    {
        $client = $this->createClientAsAdministrator();
        $this->seedDependencies();
        AllocationFactory::createOne(['arrivalAt' => new \DateTimeImmutable('2026-01-01 12:00:00')]);
        AllocationFactory::createOne(['arrivalAt' => new \DateTimeImmutable('2026-01-01 11:00:00')]);
        AllocationFactory::createOne(['arrivalAt' => new \DateTimeImmutable('2026-01-01 10:00:00')]);
        $firstPage = $client->request(Request::METHOD_GET, '/explore/allocation?limit=2&sortBy=arrivalAt&orderBy=desc');
        self::assertNull($this->findPreviousPageHref($firstPage), 'The first page has no previous link.');
        $secondPage = $client->request(Request::METHOD_GET, (string) $this->findNextPageHref($firstPage));
        $previousHref = (string) $this->findPreviousPageHref($secondPage);
        self::assertStringContainsString('limit=2', $previousHref);

        $backToFirstPage = $client->request(Request::METHOD_GET, $previousHref);

        self::assertResponseIsSuccessful();
        self::assertSame($this->extractAllocationIds($firstPage), $this->extractAllocationIds($backToFirstPage));
        self::assertNull($this->findPreviousPageHref($backToFirstPage));
    }
}
