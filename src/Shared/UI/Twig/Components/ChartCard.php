<?php

declare(strict_types=1);

namespace App\Shared\UI\Twig\Components;

use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

/**
 * A card that holds one chart. With `withheld` the title stays and the chart, its actions and its data attributes
 * are replaced by a chart placeholder, so the page keeps its layout without values (#1876).
 * See docs/03-development/twig-components.md#chartcard.
 */
#[AsTwigComponent(name: 'ChartCard', template: '@Shared/components/ChartCard.html.twig')]
final class ChartCard
{
    /** @psalm-suppress PossiblyUnusedProperty Consumed by ChartCard.html.twig. */
    public ?string $title = null;

    /** @psalm-suppress PossiblyUnusedProperty Consumed by ChartCard.html.twig. */
    public bool $withheld = false;

    /** Shape of the placeholder: `bar`, `line` or `heatmap` (see `Placeholder`). */
    public string $chart = 'bar';

    /** Height of the placeholder: `lg` or `sm`, matching the chart size class used in the content. */
    public string $size = 'lg';

    /** Bars of a bar placeholder or rows of a heatmap placeholder. */
    public int $rows = 6;

    /** Columns of a heatmap placeholder. */
    public int $columns = 12;

    /**
     * Download action in the header (#2356): exports the chart drawn inside the card as a PNG. The page's chart
     * controller must register the chart (assets/lib/chart-export-registry.js). Never shown on a withheld card.
     *
     * @psalm-suppress PossiblyUnusedProperty Consumed by ChartCard.html.twig.
     */
    public bool $download = false;

    /**
     * Title in the image; defaults to `title`. Needed when the card uses the `header` block (linked title).
     *
     * @psalm-suppress PossiblyUnusedProperty Consumed by ChartCard.html.twig.
     */
    public ?string $downloadTitle = null;

    /**
     * Context line in the image; defaults to the page's scope and period (the analysis context in the page header).
     *
     * @psalm-suppress PossiblyUnusedProperty Consumed by ChartCard.html.twig.
     */
    public ?string $downloadContext = null;

    /** @psalm-suppress PossiblyUnusedProperty Consumed by ChartCard.html.twig. */
    public ?string $headerClass = 'py-2';

    /** @psalm-suppress PossiblyUnusedProperty Consumed by ChartCard.html.twig. */
    public ?string $bodyClass = null;
}
