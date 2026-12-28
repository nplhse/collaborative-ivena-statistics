<?php

declare(strict_types=1);

namespace App\Statistics\AnalysisExplorer\Application;

use App\Statistics\AnalysisExplorer\Domain\DataSourceCapabilities;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisAxisRef;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDimensionGrain;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDimensionKey;

final readonly class ExplorerColumnGrainResolver
{
    public function affectsQuery(string $columnDimension): bool
    {
        return AnalysisDimensionKey::Time->value === $columnDimension;
    }

    public function defaultFor(
        AnalysisAxisRef $rowAxis,
        string $columnDimension,
        DataSourceCapabilities $capabilities,
    ): AnalysisDimensionGrain {
        if (!$this->affectsQuery($columnDimension)) {
            return AnalysisDimensionGrain::Total;
        }

        if ($rowAxis->isTemporalPrimary()) {
            return $rowAxis->resolvedGrain();
        }

        return $capabilities->defaultTimeGrain;
    }

    public function resolve(
        AnalysisAxisRef $rowAxis,
        string $columnDimension,
        ?AnalysisDimensionGrain $submittedGrain,
        DataSourceCapabilities $capabilities,
    ): AnalysisDimensionGrain {
        if (!$this->affectsQuery($columnDimension)) {
            return AnalysisDimensionGrain::Total;
        }

        if (AnalysisDimensionGrain::Total === $submittedGrain) {
            return AnalysisDimensionGrain::Total;
        }

        if ($rowAxis->isTemporalPrimary()) {
            return $rowAxis->resolvedGrain();
        }

        $allowedGrains = $capabilities->timeGrainsFor($columnDimension);
        if ($submittedGrain instanceof AnalysisDimensionGrain && \in_array($submittedGrain, $allowedGrains, true)) {
            return $submittedGrain;
        }

        return $this->defaultFor($rowAxis, $columnDimension, $capabilities);
    }
}
