<?php

declare(strict_types=1);

namespace App\Statistics\Application\Overview\Dto;

final readonly class OverviewIndicationRow
{
    public function __construct(
        public int $rank,
        public string $label,
        public int $count,
        public string $shareDisplay,
        public ?string $trendDisplay,
        public ?string $trendTone,
        public ?int $indicationId,
        public ?string $url,
        /** Text shown instead of count and share when the cell is hidden (#1858). */
        public ?string $suppressionLabel = null,
    ) {
    }
}
