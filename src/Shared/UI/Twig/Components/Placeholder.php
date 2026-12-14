<?php

declare(strict_types=1);

namespace App\Shared\UI\Twig\Components;

use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

/**
 * A grey, static shape that stands in for content that is withheld, for example a comparison with too few
 * contributing hospitals (#1856). It keeps the layout of the page and never contains a value; unlike the loading
 * skeletons it does not glow and is not busy. See docs/03-development/twig-components.md#placeholder.
 */
#[AsTwigComponent(name: 'Placeholder', template: '@Shared/components/Placeholder.html.twig')]
final class Placeholder
{
    public const array SHAPES = ['kpi', 'chart', 'table', 'list', 'map'];

    public const array CHARTS = ['bar', 'line', 'heatmap'];

    /** Bar heights in percent; fixed so the shape looks like a chart without suggesting a value. */
    private const array BAR_HEIGHTS = [45, 70, 55, 85, 60, 75, 40, 65, 50, 80, 58, 68];

    /** @psalm-suppress PossiblyUnusedProperty Consumed by Placeholder.html.twig. */
    public string $shape = 'chart';

    /** @psalm-suppress PossiblyUnusedProperty Consumed by Placeholder.html.twig. */
    public string $chart = 'bar';

    /** Rows of a table or list, bars of a bar chart, rows of a heatmap. */
    public int $rows = 5;

    /** Columns of a table or heatmap. */
    public int $columns = 4;

    /** The chart size class of the page (Tabler `chart-lg` or `chart-sm`) so the placeholder has the same height. */
    public string $size = 'lg';

    public function getShapeName(): string
    {
        return \in_array($this->shape, self::SHAPES, true) ? $this->shape : 'chart';
    }

    public function getChartName(): string
    {
        return \in_array($this->chart, self::CHARTS, true) ? $this->chart : 'bar';
    }

    public function getSizeClass(): string
    {
        return 'sm' === $this->size ? 'chart-sm' : 'chart-lg';
    }

    public function getRowCount(): int
    {
        return max(1, min(20, $this->rows));
    }

    public function getColumnCount(): int
    {
        return max(1, min(12, $this->columns));
    }

    /** @return list<int> bar heights in percent, one per bar */
    public function getBarHeights(): array
    {
        $bars = max(3, min(12, $this->rows));

        return \array_slice(self::BAR_HEIGHTS, 0, $bars);
    }
}
