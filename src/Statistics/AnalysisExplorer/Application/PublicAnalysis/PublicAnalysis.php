<?php

declare(strict_types=1);

namespace App\Statistics\AnalysisExplorer\Application\PublicAnalysis;

use App\Statistics\AnalysisExplorer\Application\DTO\ExplorerResultsTableViewModel;

/**
 * A saved explorer view as a guest may see it, in one language (#1801).
 */
final readonly class PublicAnalysis
{
    /**
     * @param array<string, mixed> $chartSpecs
     */
    public function __construct(
        public PublicAnalysisStatus $status,
        public array $chartSpecs = [],
        public string $defaultChartType = '',
        public ?ExplorerResultsTableViewModel $table = null,
        /** What the chart shows, with scope and period. */
        public string $summary = '',
        /** All years, the running one included: the number of hospitals changes over such a period. */
        public bool $coversWholePeriod = false,
        public ?\DateTimeImmutable $computedAt = null,
    ) {
    }

    public function isShown(): bool
    {
        return PublicAnalysisStatus::Shown === $this->status;
    }
}
