<?php

declare(strict_types=1);

namespace App\Allocation\Application\FreeText;

/**
 * Allocations the free-text evaluation counts (#1571): optionally limited to hospitals and to a period of the IVENA
 * time (`allocation.created_at`), broken down by the grouping.
 */
final readonly class FreeTextEvaluationScope
{
    /**
     * @param list<int>               $hospitalIds empty for every hospital
     * @param \DateTimeImmutable|null $from        first instant counted (inclusive)
     * @param \DateTimeImmutable|null $until       first instant no longer counted (exclusive)
     */
    public function __construct(
        public array $hospitalIds = [],
        public ?\DateTimeImmutable $from = null,
        public ?\DateTimeImmutable $until = null,
        public FreeTextGrouping $grouping = FreeTextGrouping::TOTAL,
    ) {
    }

    /**
     * Whether a cell of this scope covers every hospital and is not broken down: only such cells are shown exactly
     * below the small-cell threshold.
     */
    public function isOverallTotal(): bool
    {
        return [] === $this->hospitalIds && FreeTextGrouping::TOTAL === $this->grouping;
    }
}
