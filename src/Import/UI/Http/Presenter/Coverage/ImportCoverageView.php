<?php

declare(strict_types=1);

namespace App\Import\UI\Http\Presenter\Coverage;

use App\Shared\Application\DataCoverage\CoverageGap;

/**
 * Data coverage card of the import detail page. Dates are preformatted (`d.m.Y`, `d.m.Y H:i`)
 * because they are naive wall-clock values that must not be shifted by the Twig timezone.
 */
final readonly class ImportCoverageView
{
    /**
     * @param list<CoverageGap>        $gaps  all potential gaps, in chronological order
     * @param list<ImportCoverageWeek> $weeks calendar columns
     */
    public function __construct(
        public ImportCoverageState $state,
        public bool $detectsGaps = false,
        public int $records = 0,
        public ?string $firstAt = null,
        public ?string $lastAt = null,
        public ?string $firstDay = null,
        public ?string $lastDay = null,
        public int $periodDays = 0,
        public int $daysWithData = 0,
        public int $daysWithoutData = 0,
        public array $gaps = [],
        public array $weeks = [],
    ) {
    }

    public function isAvailable(): bool
    {
        return ImportCoverageState::Available === $this->state;
    }
}
