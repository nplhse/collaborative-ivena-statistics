<?php

declare(strict_types=1);

namespace App\Allocation\Application\DTO;

/** @psalm-immutable */
final readonly class CatalogCoverage
{
    /**
     * @param list<array{year: int, count: int, hidden?: bool}> $years a hidden year shows its presence, not its count (#1860)
     */
    public function __construct(
        public int $allocationCount,
        public int $totalAllocationCount,
        public int $hospitalCount,
        public int $dispatchAreaCount,
        public int $stateCount,
        public ?\DateTimeImmutable $firstAt,
        public ?\DateTimeImmutable $lastAt,
        public array $years,
        public bool $suppressed,
        public bool $revealSensitiveMetrics = true,
        public ?int $currentYear = null,
    ) {
    }

    public function hasData(): bool
    {
        if ($this->allocationCount > 0) {
            return true;
        }

        // Restricted hospital coverage keeps period/years without exposing volume.
        return !$this->revealSensitiveMetrics
            && ([] !== $this->years || ($this->firstAt instanceof \DateTimeImmutable && $this->lastAt instanceof \DateTimeImmutable));
    }

    public function sharePercent(): ?float
    {
        if ($this->suppressed || !$this->revealSensitiveMetrics || $this->totalAllocationCount <= 0) {
            return null;
        }

        return round((100.0 * (float) $this->allocationCount) / (float) $this->totalAllocationCount, 2);
    }

    /**
     * Year coverage as heatmap rows (default: 5 years per row, starting at 2015).
     * Years after the current year are marked as future; without a current year none are.
     *
     * @return list<list<array{year: int, count: int, intensity: float, future: bool, countHidden: bool, hasData: bool}>>
     */
    public function yearHeatmap(int $startYear = 2015, int $columns = 5, ?int $currentYear = null): array
    {
        if ($this->suppressed || [] === $this->years || $columns < 1) {
            return [];
        }

        $currentYear ??= $this->currentYear;
        $byYear = [];
        $hiddenYears = [];
        $maxYear = $startYear;
        foreach ($this->years as $row) {
            $year = $row['year'];
            $byYear[$year] = $row['count'];
            if ($row['hidden'] ?? false) {
                $hiddenYears[$year] = true;
            }
            $maxYear = max($maxYear, $year);
        }

        $span = $maxYear - $startYear + 1;
        $remainder = $span % $columns;
        if (0 !== $remainder) {
            $maxYear += $columns - $remainder;
        }

        // Only the years shown with a count set the scale (#1873): hidden years would give the size of the others
        // away, and years before the grid or after the current year are not shown with their count.
        $scaleCounts = array_filter(
            array_diff_key($byYear, $hiddenYears),
            static fn (int $year): bool => $year >= $startYear && (null === $currentYear || $year <= $currentYear),
            \ARRAY_FILTER_USE_KEY,
        );
        $peak = max([1, ...array_values($scaleCounts)]);
        $cells = [];
        for ($year = $startYear; $year <= $maxYear; ++$year) {
            $future = null !== $currentYear && $year > $currentYear;
            $rawCount = $future ? 0 : ($byYear[$year] ?? 0);
            $hasData = $rawCount > 0;
            $countHidden = $hasData && (!$this->revealSensitiveMetrics || isset($hiddenYears[$year]));
            $cells[] = [
                'year' => $year,
                'count' => $countHidden ? 0 : $rawCount,
                'intensity' => $hasData
                    ? ($countHidden ? 0.55 : round($rawCount / $peak, 4))
                    : 0.0,
                'future' => $future,
                'countHidden' => $countHidden,
                'hasData' => $hasData,
            ];
        }

        /** @var list<list<array{year: int, count: int, intensity: float, future: bool, countHidden: bool, hasData: bool}>> $rows */
        $rows = array_chunk($cells, $columns);

        return $rows;
    }

    public static function empty(): self
    {
        return new self(0, 0, 0, 0, 0, null, null, [], false);
    }
}
