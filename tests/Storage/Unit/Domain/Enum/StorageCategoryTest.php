<?php

declare(strict_types=1);

namespace App\Tests\Storage\Unit\Domain\Enum;

use App\Storage\Domain\Enum\StorageCategory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every category has its own color and icon, so the segmented bar and the legend stay distinguishable.
 */
final class StorageCategoryTest extends TestCase
{
    /**
     * @return iterable<string, array{StorageCategory, string}>
     */
    public static function colors(): iterable
    {
        yield 'database' => [StorageCategory::Database, '#206bc4'];
        yield 'imports' => [StorageCategory::Imports, '#2fb344'];
        yield 'media' => [StorageCategory::Media, '#f76707'];
        yield 'application' => [StorageCategory::Application, '#ae3ec9'];
        yield 'temporary' => [StorageCategory::Temporary, '#f59f00'];
        yield 'other' => [StorageCategory::Other, '#868e96'];
    }

    #[DataProvider('colors')]
    public function testHasItsOwnColor(StorageCategory $category, string $expected): void
    {
        $color = $category->color();

        self::assertSame($expected, $color);
    }

    /**
     * @return iterable<string, array{StorageCategory, string}>
     */
    public static function icons(): iterable
    {
        yield 'database' => [StorageCategory::Database, 'fas fa-database'];
        yield 'imports' => [StorageCategory::Imports, 'fas fa-file-import'];
        yield 'media' => [StorageCategory::Media, 'fas fa-photo-film'];
        yield 'application' => [StorageCategory::Application, 'fas fa-code'];
        yield 'temporary' => [StorageCategory::Temporary, 'fas fa-broom'];
        yield 'other' => [StorageCategory::Other, 'fas fa-box-archive'];
    }

    #[DataProvider('icons')]
    public function testHasItsOwnIcon(StorageCategory $category, string $expected): void
    {
        $icon = $category->icon();

        self::assertSame($expected, $icon);
    }
}
