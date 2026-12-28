<?php

declare(strict_types=1);

namespace App\Statistics\AnalysisExplorer\Application;

use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisMetricKey;

final readonly class ExplorerMetricSummabilityPolicy
{
    public function isSummable(AnalysisMetricKey $metricKey): bool
    {
        return $metricKey->isAdditive();
    }

    public function supportsPercentShare(AnalysisMetricKey $metricKey): bool
    {
        return $this->isSummable($metricKey)
            && !$metricKey->isShareDisplay();
    }
}
