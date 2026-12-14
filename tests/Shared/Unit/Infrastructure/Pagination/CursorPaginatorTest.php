<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\Infrastructure\Pagination;

use App\Shared\Infrastructure\Pagination\CursorPaginator;
use App\Shared\Infrastructure\Pagination\ResultCount;
use PHPUnit\Framework\TestCase;

final class CursorPaginatorTest extends TestCase
{
    public function testExposesItsItems(): void
    {
        $paginator = new CursorPaginator([['id' => 1], ['id' => 2]], 2, 'next', 'prev', ResultCount::exact(9), 'current');

        self::assertSame([['id' => 1], ['id' => 2]], $paginator->getItems());
        self::assertSame([['id' => 1], ['id' => 2]], iterator_to_array($paginator));
        self::assertCount(2, $paginator);
        self::assertFalse($paginator->isEmpty());
    }

    public function testExposesPageSizeAndCurrentCursor(): void
    {
        $paginator = new CursorPaginator([['id' => 1], ['id' => 2]], 2, 'next', 'prev', ResultCount::exact(9), 'current');

        self::assertSame(2, $paginator->getItemsPerPage());
        self::assertSame('current', $paginator->getCursor());
    }

    public function testExposesTheNeighbourCursors(): void
    {
        $paginator = new CursorPaginator([['id' => 1], ['id' => 2]], 2, 'next', 'prev', ResultCount::exact(9), 'current');

        self::assertTrue($paginator->hasNext());
        self::assertTrue($paginator->hasPrevious());
        self::assertSame('next', $paginator->getNextCursor());
        self::assertSame('prev', $paginator->getPreviousCursor());
    }

    public function testAnExactCountGivesTheLastPage(): void
    {
        // 9 rows at 2 per page: pages 1–4 are full, page 5 holds the last row.
        $paginator = new CursorPaginator([['id' => 1], ['id' => 2]], 2, 'next', 'prev', ResultCount::exact(9), 'current');

        self::assertSame(9, $paginator->getResultCount()?->count);
        self::assertSame(5, $paginator->getLastPage());
        self::assertSame('', $paginator->getInfo());
    }

    public function testSerializesThePreviousCursorAndAnExactTotal(): void
    {
        $paginator = new CursorPaginator([['id' => 1], ['id' => 2]], 2, 'next', 'prev', ResultCount::exact(9), 'current');

        $json = $paginator->jsonSerialize();

        self::assertSame('prev', $json['previous_cursor']);
        self::assertSame(9, $json['total']);
        self::assertFalse($json['total_is_lower_bound']);
    }

    public function testALowerBoundHasNoLastPage(): void
    {
        $paginator = new CursorPaginator([['id' => 1]], 50, 'next', null, ResultCount::moreThan(10_000));

        self::assertTrue($paginator->getResultCount()?->isLowerBound);
        self::assertNull($paginator->getLastPage());
    }

    public function testSerializesALowerBoundTotal(): void
    {
        $paginator = new CursorPaginator([['id' => 1]], 50, 'next', null, ResultCount::moreThan(10_000));

        $json = $paginator->jsonSerialize();

        self::assertSame(10_000, $json['total']);
        self::assertTrue($json['total_is_lower_bound']);
    }

    public function testBoundaryPagesHaveNoLinks(): void
    {
        $paginator = new CursorPaginator([], 25, null);

        self::assertTrue($paginator->isEmpty());
        self::assertFalse($paginator->hasNext());
        self::assertFalse($paginator->hasPrevious());
        self::assertNull($paginator->getNextUrl());
        self::assertNull($paginator->getPreviousUrl());
        self::assertNull($paginator->getLastPage());
    }

    public function testUrlsNeedAGenerator(): void
    {
        $paginator = new CursorPaginator([['id' => 1]], 25, 'next', 'prev');

        $this->expectException(\LogicException::class);

        $paginator->getNextUrl();
    }

    public function testUrlsComeFromTheGenerator(): void
    {
        $paginator = new CursorPaginator([['id' => 1]], 25, 'next', 'prev');

        $withUrls = $paginator->withCursorUrlGenerator(static fn (string $cursor): string => '/list?cursor='.$cursor);

        self::assertSame('/list?cursor=next', $withUrls->getNextUrl());
        self::assertSame('/list?cursor=prev', $withUrls->getPreviousUrl());
        self::assertSame([['id' => 1]], $withUrls->getItems());
    }
}
