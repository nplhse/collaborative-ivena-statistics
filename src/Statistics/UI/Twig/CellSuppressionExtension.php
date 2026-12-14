<?php

declare(strict_types=1);

namespace App\Statistics\UI\Twig;

use App\Statistics\Application\CellSuppression\CellSuppressionLabel;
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
}
