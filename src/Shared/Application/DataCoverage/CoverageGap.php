<?php

declare(strict_types=1);

namespace App\Shared\Application\DataCoverage;

/**
 * Consecutive days without data. Both days belong to the gap.
 */
final readonly class CoverageGap
{
    public function __construct(
        public \DateTimeImmutable $firstDay,
        public \DateTimeImmutable $lastDay,
        public int $days,
    ) {
    }
}
