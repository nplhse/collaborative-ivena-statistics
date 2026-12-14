<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\UI\Twig\Components;

use App\Shared\UI\Twig\Components\Placeholder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PlaceholderTest extends TestCase
{
    /** @return iterable<string, array{string, string, string}> */
    public static function names(): iterable
    {
        yield 'known shape and chart' => ['table', 'heatmap', 'table/heatmap'];
        yield 'unknown shape falls back to chart' => ['pie', 'line', 'chart/line'];
        yield 'unknown chart falls back to bar' => ['chart', 'donut', 'chart/bar'];
    }

    #[DataProvider('names')]
    public function testUnknownNamesFallBackToTheDefaults(string $shape, string $chart, string $expected): void
    {
        $placeholder = new Placeholder();
        $placeholder->shape = $shape;
        $placeholder->chart = $chart;

        self::assertSame($expected, $placeholder->getShapeName().'/'.$placeholder->getChartName());
    }

    /** @return iterable<string, array{int, int, int, int, int}> */
    public static function counts(): iterable
    {
        yield 'within the limits' => [5, 4, 5, 4, 5];
        yield 'below the limits' => [0, 0, 1, 1, 3];
        yield 'above the limits' => [50, 30, 20, 12, 12];
    }

    #[DataProvider('counts')]
    public function testRowsColumnsAndBarsStayWithinTheirLimits(int $rows, int $columns, int $expectedRows, int $expectedColumns, int $expectedBars): void
    {
        $placeholder = new Placeholder();
        $placeholder->rows = $rows;
        $placeholder->columns = $columns;

        self::assertSame(
            [$expectedRows, $expectedColumns, $expectedBars],
            [$placeholder->getRowCount(), $placeholder->getColumnCount(), \count($placeholder->getBarHeights())],
        );
    }

    public function testSmallSizeUsesTheSmallChartClass(): void
    {
        $placeholder = new Placeholder();
        $placeholder->size = 'sm';

        self::assertSame('chart-sm', $placeholder->getSizeClass());
    }
}
