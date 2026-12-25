<?php

declare(strict_types=1);

namespace App\Statistics\UI\Twig;

use App\Statistics\Application\CellSuppression\CellSuppressionLabel;
use App\Statistics\Application\CellSuppression\HiddenChartValues;
use Twig\Attribute\AsTwigFunction;

final readonly class CellSuppressionExtension
{
    public function __construct(
        private CellSuppressionLabel $cellSuppressionLabel,
    ) {
    }

    /**
     * Whether this request hid a cell as "< 10" or "< 3 hospitals" (#1858), so the page explains the texts once.
     */
    #[AsTwigFunction(name: 'stats_cells_suppressed')]
    public function cellsSuppressed(): bool
    {
        return $this->cellSuppressionLabel->wasUsed();
    }

    /**
     * The short form of the text of a hidden cell for phones and wide printed tables (#3148, #3181), or null.
     */
    #[AsTwigFunction(name: 'stats_cell_suppression_short')]
    public function shortForm(string $label): ?string
    {
        return $this->cellSuppressionLabel->shortForm($label);
    }

    /**
     * Whether a chart shows nothing because its values are hidden (#2996), for `allHidden` of the ChartCard.
     *
     * @param array<mixed> $values
     * @param array<mixed> $suppressedLabels
     */
    #[AsTwigFunction(name: 'stats_all_values_hidden')]
    public function allValuesHidden(array $values, array $suppressedLabels): bool
    {
        return HiddenChartValues::areAll($values, $suppressedLabels);
    }
}
