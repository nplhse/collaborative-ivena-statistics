<?php

declare(strict_types=1);

namespace App\Tests\Content\Unit\Application\Page;

use App\Content\Application\Page\PageContentBands;
use PHPUnit\Framework\TestCase;

final class PageContentBandsTest extends TestCase
{
    public function testFullWidthBlocksStandAloneAndOtherNeighboursShareABand(): void
    {
        $bands = PageContentBands::build([
            ['type' => 'hero', 'data' => []],
            ['type' => 'key_figures', 'data' => []],
            ['type' => 'headline', 'data' => []],
            ['type' => 'richtext', 'data' => []],
            ['type' => 'hero', 'data' => []],
            ['type' => 'cta', 'data' => []],
        ]);

        self::assertSame(
            [[true, [0]], [true, [1]], [false, [2, 3]], [true, [4]], [false, [5]]],
            array_map(static fn (array $band): array => [$band['fullWidth'], array_keys($band['blocks'])], $bands),
        );
    }

    public function testABackgroundChangeStartsANewBand(): void
    {
        $bands = PageContentBands::build([
            ['type' => 'headline', 'shaded' => true, 'data' => []],
            ['type' => 'richtext', 'shaded' => true, 'data' => []],
            ['type' => 'richtext', 'data' => []],
            ['type' => 'hero', 'shaded' => true, 'data' => []],
        ]);

        self::assertSame(
            [[true, [0, 1]], [false, [2]], [true, [3]]],
            array_map(static fn (array $band): array => [$band['shaded'], array_keys($band['blocks'])], $bands),
        );
    }

    public function testADisabledBlockDoesNotSplitABand(): void
    {
        $bands = PageContentBands::build([
            ['type' => 'headline', 'data' => []],
            ['type' => 'hero', 'enabled' => false, 'data' => []],
            ['type' => 'richtext', 'enabled' => true, 'data' => []],
        ]);

        self::assertCount(1, $bands);
        self::assertSame([0, 2], array_keys($bands[0]['blocks']));
    }
}
