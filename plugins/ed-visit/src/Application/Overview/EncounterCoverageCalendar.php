<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Application\Overview;

use App\Shared\Application\DataCoverage\CoverageGap;
use App\Shared\Application\DataCoverage\CoverageState;

/**
 * The stored visits of one hospital per month (#3247). The imports store no export period, so only a whole month without
 * visits between the first and the last visit is a possible gap. Shorter outages stay invisible.
 */
final readonly class EncounterCoverageCalendar
{
    /**
     * @param list<EncounterCoverageMonth> $months from the month of the first visit to the current month, or to the month
     *                                             of the last visit when that is later
     */
    private function __construct(
        public array $months,
    ) {
    }

    /**
     * @param array<string, array<string, int>> $visits first day of the month `Y-m-d` => arrival route => visits, only months with visits
     */
    public static function fromVisits(array $visits, \DateTimeImmutable $now): self
    {
        if ([] === $visits) {
            return new self([]);
        }

        $currentMonth = $now->format('Y-m-01');
        $lastMonth = max(array_keys($visits));
        $end = max($lastMonth, $currentMonth);
        $months = [];
        for ($month = new \DateTimeImmutable(min(array_keys($visits))); ($key = $month->format('Y-m-d')) <= $end; $month = $month->modify('+1 month')) {
            $count = array_sum($visits[$key] ?? []);
            $state = match (true) {
                $key === $currentMonth => CoverageState::InProgress,
                $count > 0 => CoverageState::Covered,
                $key > $lastMonth => CoverageState::NotDelivered,
                default => CoverageState::Gap,
            };
            $months[] = new EncounterCoverageMonth($month, $state, $count);
        }

        return new self($months);
    }

    /**
     * Consecutive months without visits are one gap.
     *
     * @return list<CoverageGap>
     */
    public function gaps(): array
    {
        $gaps = [];
        $firstDay = null;
        foreach ($this->months as $month) {
            if (CoverageState::Gap === $month->state) {
                $firstDay ??= $month->month;
            } elseif ($firstDay instanceof \DateTimeImmutable) {
                $lastDay = $month->month->modify('-1 day');
                $gaps[] = new CoverageGap($firstDay, $lastDay, (int) $firstDay->diff($lastDay)->days + 1);
                $firstDay = null;
            }
        }

        return $gaps;
    }
}
