<?php

declare(strict_types=1);

namespace App\Tests\Content\Unit\Application\Icon;

use App\Content\Application\Icon\ContentIconCatalog;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The icons editors choose from (#2569). That every icon is installed is checked by `IconFilesTest`.
 */
#[CoversClass(ContentIconCatalog::class)]
final class ContentIconCatalogTest extends TestCase
{
    public function testEveryIconIsATablerIconNameAndListedOnce(): void
    {
        $icons = array_merge(...array_values(ContentIconCatalog::ICONS));

        foreach ($icons as $icon) {
            self::assertMatchesRegularExpression('/^tabler:[a-z0-9]+(?:-[a-z0-9]+)*$/', $icon);
        }
        self::assertSame($icons, array_values(array_unique($icons)));
    }

    public function testContainsOnlyListedIcons(): void
    {
        self::assertTrue(ContentIconCatalog::contains('tabler:building-hospital'));
        self::assertFalse(ContentIconCatalog::contains('tabler:arrow-left'));
        self::assertFalse(ContentIconCatalog::contains('building-hospital'));
    }
}
