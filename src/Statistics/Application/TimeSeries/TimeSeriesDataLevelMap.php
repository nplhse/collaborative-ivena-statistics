<?php

declare(strict_types=1);

namespace App\Statistics\Application\TimeSeries;

use App\Allocation\Application\DTO\MyHospitals\CoveredPeriod;
use App\Allocation\Application\DTO\MyHospitals\HospitalDataSnapshot;
use App\Allocation\Application\Hospital\MyHospitals\DataStatusFindingRules;
use App\Statistics\Application\DTO\StatisticsPeriodBounds;

/**
 * The data level of each point of a time series, from the imports of the hospitals of a scope (#2997).
 *
 * A hospital takes part in a point when the point lies between its first and its last day with data; before and after,
 * the hospital has not joined yet or has not delivered yet, which changes the number of hospitals, not the level. Only
 * the days of the point within these limits count. For
 * one hospital, a point is complete when imports cover each of its days, partial when they cover a part or allocations
 * exist without a known import period, and missing otherwise. Over the hospitals that take part, the point is missing
 * when all of them are missing (or none takes part), complete when all of them are complete, and partial otherwise.
 *
 * Without detail (a scope with foreign hospitals, design guidelines "Time series"), a partial point counts as
 * complete: the mark would tell that a single foreign hospital lacks data. A missing point stays missing, because then
 * no hospital of the scope has data.
 */
final readonly class TimeSeriesDataLevelMap
{
    /**
     * @param list<array{first: \DateTimeImmutable, last: \DateTimeImmutable, periods: list<CoveredPeriod>, volumes: array<string, int>}> $hospitals
     */
    private function __construct(
        private TimeSeriesGrain $grain,
        private array $hospitals,
        private bool $detailed,
    ) {
    }

    /**
     * @param list<HospitalDataSnapshot> $snapshots
     */
    public static function fromSnapshots(TimeSeriesGrain $grain, array $snapshots, bool $detailed): self
    {
        $hospitals = [];
        foreach ($snapshots as $snapshot) {
            $periods = self::merged($snapshot->coveredPeriods);
            $firsts = [];
            $lasts = [];
            if ([] !== $periods) {
                $firsts[] = $periods[0]->firstDay;
                $lasts[] = $periods[\count($periods) - 1]->lastDay;
            }
            if ($snapshot->firstAllocationAt instanceof \DateTimeImmutable) {
                $firsts[] = $snapshot->firstAllocationAt->setTime(0, 0);
            }
            if ($snapshot->lastAllocationAt instanceof \DateTimeImmutable) {
                $lasts[] = $snapshot->lastAllocationAt->setTime(0, 0);
            }
            if ([] === $firsts || [] === $lasts) {
                continue;
            }

            $first = min($firsts);
            $last = max($lasts);
            $recordsPerDay = $snapshot->allocationCount / ((int) $first->diff($last)->days + 1);
            $hospitals[] = [
                'first' => $first,
                'last' => $last,
                'periods' => self::bridged($periods, $recordsPerDay),
                'volumes' => $snapshot->monthlyVolumes,
            ];
        }

        return new self($grain, $hospitals, $detailed);
    }

    /**
     * @param string $key `YYYY-MM` or `YYYY-MM-DD`, as {@see TimeSeriesAxisFiller} writes it
     */
    public function level(string $key): TimeSeriesDataLevel
    {
        $format = TimeSeriesGrain::Day === $this->grain ? '!Y-m-d' : '!Y-m';
        $first = \DateTimeImmutable::createFromFormat($format, $key);
        if (!$first instanceof \DateTimeImmutable) {
            return TimeSeriesDataLevel::Missing;
        }

        return $this->levelBetween($first, TimeSeriesGrain::Day === $this->grain ? $first : $first->modify('last day of this month'));
    }

    /**
     * The level of a period of any length, given by its first and last day.
     */
    public function levelBetween(\DateTimeImmutable $first, \DateTimeImmutable $last): TimeSeriesDataLevel
    {
        $levels = [];
        foreach ($this->hospitals as $hospital) {
            if ($hospital['last'] < $first || $hospital['first'] > $last) {
                continue;
            }

            // Days before the first and after the last day with data are not part of the hospital's time series.
            $from = max($first, $hospital['first']);
            $to = min($last, $hospital['last']);
            $days = (int) $from->diff($to)->days + 1;
            $covered = self::coveredDays($hospital['periods'], $from, $to);
            $allocations = self::volumeOfWholeMonths($hospital['volumes'], $first, $last);
            $levels[] = match (true) {
                $covered >= $days => TimeSeriesDataLevel::Complete,
                $covered > 0, $allocations > 0 => TimeSeriesDataLevel::Partial,
                default => TimeSeriesDataLevel::Missing,
            };
        }

        $missing = array_filter($levels, static fn (TimeSeriesDataLevel $level): bool => TimeSeriesDataLevel::Missing === $level);
        if (\count($missing) === \count($levels)) {
            return TimeSeriesDataLevel::Missing;
        }

        $complete = array_filter($levels, static fn (TimeSeriesDataLevel $level): bool => TimeSeriesDataLevel::Complete === $level);
        if (!$this->detailed || \count($complete) === \count($levels)) {
            return TimeSeriesDataLevel::Complete;
        }

        return TimeSeriesDataLevel::Partial;
    }

    /**
     * The first day with data of any hospital, or null when no hospital has data.
     */
    public function firstDay(): ?\DateTimeImmutable
    {
        return [] === $this->hospitals ? null : min(array_column($this->hospitals, 'first'));
    }

    /**
     * Whether a hospital lacks imported days of the period between its first and its last day with data (#2996), by the
     * same rules as {@see level()}. Without detail always false: the mark would tell that a foreign hospital lacks data.
     */
    public function isIncomplete(StatisticsPeriodBounds $period): bool
    {
        if (!$this->detailed) {
            return false;
        }

        foreach ($this->hospitals as $hospital) {
            $from = $hospital['first'];
            $to = $hospital['last'];
            if ($period->from instanceof \DateTimeImmutable) {
                $from = max($from, $period->from->setTime(0, 0));
            }
            if ($period->toExclusive instanceof \DateTimeImmutable) {
                $to = min($to, $period->toExclusive->modify('-1 microsecond')->setTime(0, 0));
            }
            if ($from <= $to && self::coveredDays($hospital['periods'], $from, $to) < (int) $from->diff($to)->days + 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Overlapping and adjacent periods are merged, so overlapping imports count once.
     *
     * @param list<CoveredPeriod> $periods
     *
     * @return list<CoveredPeriod>
     */
    private static function merged(array $periods): array
    {
        usort($periods, static fn (CoveredPeriod $a, CoveredPeriod $b): int => $a->firstDay <=> $b->firstDay);

        $merged = [];
        foreach ($periods as $period) {
            $first = $period->firstDay->setTime(0, 0);
            $last = $period->lastDay->setTime(0, 0);
            $previous = array_pop($merged);
            if (null !== $previous && $first <= $previous->lastDay->modify('+1 day')) {
                $merged[] = new CoveredPeriod($previous->firstDay, max($previous->lastDay, $last));

                continue;
            }
            if (null !== $previous) {
                $merged[] = $previous;
            }
            $merged[] = new CoveredPeriod($first, $last);
        }

        return $merged;
    }

    /**
     * IVENA files carry no export period, so it is derived from the first and the last record, and a day without
     * records at the edge of an export looks like a gap. As for the day gaps in My Hospitals (#1092), a gap between two
     * imports counts only when the hospital would normally have recorded at least
     * {@see DataStatusFindingRules::DAY_GAP_MIN_EXPECTED_RECORDS} records in it; a shorter gap is bridged.
     *
     * @param list<CoveredPeriod> $periods merged and sorted
     *
     * @return list<CoveredPeriod>
     */
    private static function bridged(array $periods, float $recordsPerDay): array
    {
        $bridged = [];
        foreach ($periods as $period) {
            $previous = array_pop($bridged);
            if (null !== $previous) {
                $gapDays = (int) $previous->lastDay->diff($period->firstDay)->days - 1;
                if ($recordsPerDay * (float) $gapDays < DataStatusFindingRules::DAY_GAP_MIN_EXPECTED_RECORDS) {
                    $bridged[] = new CoveredPeriod($previous->firstDay, $period->lastDay);

                    continue;
                }
                $bridged[] = $previous;
            }
            $bridged[] = $period;
        }

        return $bridged;
    }

    /**
     * Allocations in the months that lie completely in the period; volumes are known per month only.
     *
     * @param array<string, int> $volumes keyed by `YYYY-MM`
     */
    private static function volumeOfWholeMonths(array $volumes, \DateTimeImmutable $first, \DateTimeImmutable $last): int
    {
        $from = (1 === (int) $first->format('j') ? $first : $first->modify('first day of next month'))->format('Y-m');
        $before = $last->modify('+1 day')->format('Y-m');

        return array_sum(array_filter($volumes, static fn (string $month): bool => $month >= $from && $month < $before, \ARRAY_FILTER_USE_KEY));
    }

    /**
     * @param list<CoveredPeriod> $periods
     */
    private static function coveredDays(array $periods, \DateTimeImmutable $from, \DateTimeImmutable $to): int
    {
        $days = 0;
        foreach ($periods as $period) {
            $start = max($period->firstDay, $from);
            $end = min($period->lastDay, $to);
            if ($end >= $start) {
                $days += (int) $start->diff($end)->days + 1;
            }
        }

        return $days;
    }
}
