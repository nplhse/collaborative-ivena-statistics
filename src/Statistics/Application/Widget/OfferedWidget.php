<?php

declare(strict_types=1);

namespace App\Statistics\Application\Widget;

use App\Statistics\Contract\Widget\StatisticsWidget;
use App\Statistics\Contract\Widget\WidgetQuery;

/**
 * A widget the viewer may see for the scope and period of the query.
 */
final readonly class OfferedWidget
{
    public function __construct(
        public StatisticsWidget $widget,
        public WidgetQuery $query,
    ) {
    }
}
