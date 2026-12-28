<?php

declare(strict_types=1);

namespace App\Statistics\Application\SummarizedReport\TransportTimeProfile\Dto;

final readonly class TransportTimeProfileMatrixRow
{
    /**
     * @param array<string, TransportTimeProfileCell> $cells
     */
    public function __construct(
        public string $key,
        public string $label,
        public string $kind,
        public array $cells,
        public ?float $overallPercent = null,
        /** Shown instead of the label, which is then the tooltip (#3003). */
        public ?string $shortLabel = null,
        /** Shown instead of the overall share when it is hidden (#3202). */
        public ?string $overallSuppressionLabel = null,
    ) {
    }
}
