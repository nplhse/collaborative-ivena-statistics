<?php

declare(strict_types=1);

namespace App\Statistics\ClosureAnalytics\Application\DTO;

use App\Shared\Application\DataCoverage\CoverageGap;
use App\Shared\Application\DataCoverage\CoverageState;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureCoverage;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeClock;

/**
 * Coverage of one hospital by its completed imports of one type, from the derived or manual export periods.
 * Imports without a period are counted separately; while one exists, gaps may be overstated.
 */
final readonly class ClosureImportCoverage
{
    public const string ALLOCATIONS = 'allocations';
    public const string CLOSURES = 'closures';

    public function __construct(
        public string $kind,
        public int $imports,
        public int $withoutPeriod,
        public ClosureCoverage $coverage,
    ) {
    }

    public function hasImports(): bool
    {
        return $this->imports > 0;
    }

    public function firstDay(): ?\DateTimeImmutable
    {
        $ranges = $this->coverage->ranges();

        return [] === $ranges ? null : $ranges[0][0];
    }

    public function lastDay(): ?\DateTimeImmutable
    {
        $ranges = $this->coverage->ranges();

        return [] === $ranges ? null : $ranges[\count($ranges) - 1][1]->modify('-1 second')->setTime(0, 0);
    }

    /**
     * @return list<CoverageGap>
     */
    public function gaps(): array
    {
        return array_map(
            static function (array $gap): CoverageGap {
                $firstDay = $gap[0]->setTime(0, 0);
                $lastDay = $gap[1]->modify('-1 second')->setTime(0, 0);

                return new CoverageGap($firstDay, $lastDay, (int) $firstDay->diff($lastDay)->days + 1);
            },
            $this->coverage->gaps(),
        );
    }

    /**
     * Every month from the first covered day to the current month. Only the periods of the imports count, so a month
     * without records is covered as well.
     *
     * @return list<ClosureImportCoverageMonth>
     */
    public function months(\DateTimeImmutable $now): array
    {
        $firstDay = $this->firstDay();
        $lastDay = $this->lastDay();
        if (!$firstDay instanceof \DateTimeImmutable || !$lastDay instanceof \DateTimeImmutable) {
            return [];
        }

        $currentMonth = ClosureVolumeClock::wall($now)->modify('first day of this month')->setTime(0, 0);
        $months = [];
        for ($month = $firstDay->modify('first day of this month')->setTime(0, 0); $month <= $currentMonth; $month = $month->modify('+1 month')) {
            $days = (int) $month->format('t');
            $coveredDays = \count($this->coverage->coveredDays($month, $month->modify('+1 month')));
            $state = match (true) {
                $month == $currentMonth => CoverageState::InProgress,
                $coveredDays === $days => CoverageState::Covered,
                $coveredDays > 0 => CoverageState::Partial,
                $month > $lastDay => CoverageState::NotDelivered,
                default => CoverageState::Gap,
            };
            $months[] = new ClosureImportCoverageMonth($month, $state, $coveredDays, $days);
        }

        return $months;
    }
}
