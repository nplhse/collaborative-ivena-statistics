<?php

declare(strict_types=1);

namespace App\Statistics\Application\IndicationDashboard\DTO;

final readonly class IndicationSummaryDeck
{
    /**
     * @param list<IndicationSummarySegment> $genderSegments
     * @param list<IndicationSummarySegment> $urgencySegments
     */
    public function __construct(
        public int $caseCount,
        public array $genderSegments,
        public array $urgencySegments,
        /** Text shown instead of the case count when it is hidden (#1858). */
        public ?string $caseCountSuppressionLabel = null,
    ) {
    }
}
