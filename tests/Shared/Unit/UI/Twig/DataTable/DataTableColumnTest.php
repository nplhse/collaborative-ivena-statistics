<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\UI\Twig\DataTable;

use App\Shared\UI\Twig\DataTable\DataTableColumn;
use App\Shared\UI\Twig\DataTable\DataTableColumnType;
use PHPUnit\Framework\TestCase;

final class DataTableColumnTest extends TestCase
{
    public function testFromArrayHydratesTypeOptionsAndVisibility(): void
    {
        $column = DataTableColumn::fromArray([
            'key' => 'location',
            'label' => 'label.location',
            'type' => 'badge',
            'property' => 'location',
            'sortable' => true,
            'sortKey' => 'location',
            'width' => 'col-1',
            'visible' => false,
            'configurable' => true,
            'required' => true,
            'badgePalette' => 'hospital_location',
            'numberProperty' => 'beds',
            'emptyValue' => '—',
        ]);

        self::assertSame('location', $column->key);
        self::assertSame(DataTableColumnType::Badge, $column->type);
        self::assertSame('location', $column->resolvedSortKey());
        self::assertFalse($column->visible);
        self::assertTrue($column->configurable);
        self::assertTrue($column->required);
        self::assertSame('hospital_location', $column->option('badgePalette'));
        self::assertSame('beds', $column->option('numberProperty'));
        self::assertSame('—', $column->option('emptyValue'));
    }

    public function testUnknownTypeFallsBackToText(): void
    {
        $column = DataTableColumn::fromArray([
            'key' => 'name',
            'type' => 'not-a-type',
        ]);

        self::assertSame(DataTableColumnType::Text, $column->type);
        self::assertSame('name', $column->property);
        self::assertFalse($column->configurable);
        self::assertFalse($column->required);
    }

    public function testNonEnumTypeAndNonArrayOptionsAreIgnored(): void
    {
        $column = DataTableColumn::fromArray([
            'key' => 'name',
            'type' => 12,
            'options' => 'invalid',
            'fallback' => 'createdAt',
        ]);

        self::assertSame(DataTableColumnType::Text, $column->type);
        self::assertSame('createdAt', $column->fallbackProperty);
        self::assertNull($column->option('route'));
    }

    public function testTypedColumnInstanceIsKept(): void
    {
        $column = DataTableColumn::fromArray([
            'key' => 'hospital',
            'type' => DataTableColumnType::Link,
        ]);

        self::assertSame(DataTableColumnType::Link, $column->type);
    }

    public function testFromMixedReturnsExistingColumn(): void
    {
        $column = new DataTableColumn('name', 'Name');

        self::assertSame($column, DataTableColumn::fromMixed($column));
    }

    public function testMissingKeyThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        DataTableColumn::fromArray(['label' => 'Name']);
    }
}
