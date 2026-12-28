<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\AnalysisExplorer\UI\Http\Navigation;

use App\Statistics\AnalysisExplorer\UI\Http\Navigation\ExplorerLibraryFilter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\InputBag;

final class ExplorerLibraryFilterTest extends TestCase
{
    public function testReadsTheFiltersOfTheAddress(): void
    {
        $filter = ExplorerLibraryFilter::fromQuery(new InputBag([
            'tab' => 'my_views',
            'origin' => 'public',
            'dimension' => 'urgency',
            'search' => ' resus ',
            'page' => '2',
        ]));

        self::assertSame('my_views', $filter->tab);
        self::assertSame('public', $filter->origin);
        self::assertSame('urgency', $filter->dimension);
        self::assertSame('resus', $filter->search);
        self::assertSame(2, $filter->page);
        self::assertNull($filter->category);
    }

    public function testInvalidValuesSetNoFilter(): void
    {
        $filter = ExplorerLibraryFilter::fromQuery(new InputBag([
            'tab' => 'evil',
            'origin' => 'evil',
            'search' => "\xFF",
            'page' => '-1',
        ]));

        self::assertSame('all', $filter->tab);
        self::assertSame('all', $filter->origin);
        self::assertNull($filter->search);
        self::assertSame(1, $filter->page);
    }
}
