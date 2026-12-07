<?php

declare(strict_types=1);

namespace App\Statistics\Application\Overview;

use App\Statistics\Application\Overview\Dto\OverviewChartsViewModel;
use App\Statistics\Application\Overview\Dto\OverviewIndicationRow;

final readonly class OverviewExecutiveDashboardViewModel
{
    /**
     * @param array{rows: list<OverviewIndicationRow>, donut: array{labels: list<string>, values: list<int>}, insightsUrl: string} $indication
     */
    public function __construct(
        public array $indication,
        public OverviewChartsViewModel $charts,
    ) {
    }
}
