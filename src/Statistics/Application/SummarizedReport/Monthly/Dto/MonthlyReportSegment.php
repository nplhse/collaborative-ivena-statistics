<?php

declare(strict_types=1);

namespace App\Statistics\Application\SummarizedReport\Monthly\Dto;

final readonly class MonthlyReportSegment
{
    public function __construct(
        public string $label,
        public int $count,
        public float $percent,
        public string $barClass,
        public ?float $percentDeltaPp = null,
        /** Text shown instead of count and share when the cell is hidden (#1858). */
        public ?string $suppressionLabel = null,
        /** Shown instead of the label, which is then the tooltip (#3003). */
        public ?string $shortLabel = null,
    ) {
    }
}
