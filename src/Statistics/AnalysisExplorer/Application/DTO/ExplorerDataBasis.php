<?php

declare(strict_types=1);

namespace App\Statistics\AnalysisExplorer\Application\DTO;

/**
 * How many allocations of the scope with its filters an analysis evaluates (ADR 059, section 5).
 */
final readonly class ExplorerDataBasis
{
    public function __construct(
        public int $included,
        public int $total,
    ) {
    }

    /**
     * The exact share in percent; `format_share` rounds it.
     */
    public function sharePercent(): float
    {
        return $this->included * 100 / $this->total;
    }
}
