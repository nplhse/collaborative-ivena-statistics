<?php

declare(strict_types=1);

namespace App\Import\UI\Http\Presenter\Coverage;

use App\Shared\Application\DataCoverage\CoverageState;

/**
 * One day of the coverage calendar. Days before the first or after the last record only pad
 * the first and last week and are rendered blank.
 */
final readonly class ImportCoverageCell
{
    /** Colour steps for days with records, like GitHub's contribution calendar. */
    public const int LEVELS = 4;

    /**
     * @param CoverageState|null $state null outside the period of the import
     * @param int<0, 4>          $level 1..4 relative to the busiest day, 0 without records
     */
    public function __construct(
        public string $day,
        public ?CoverageState $state,
        public int $count = 0,
        public int $level = 0,
    ) {
    }
}
