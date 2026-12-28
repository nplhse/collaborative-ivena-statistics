<?php

declare(strict_types=1);

namespace App\Statistics\Application\TimeSeries;

use App\Allocation\Application\DTO\MyHospitals\HospitalDataSnapshot;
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
     * @param list<array{delivered: DeliveredPeriods, volumes: array<string, int>}> $hospitals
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
            $delivered = DeliveredPeriods::fromSnapshot($snapshot);
            if ($delivered instanceof DeliveredPeriods) {
                $hospitals[] = ['delivered' => $delivered, 'volumes' => $snapshot->monthlyVolumes];
            }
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
            if ($hospital['delivered']->lastDay < $first || $hospital['delivered']->firstDay > $last) {
                continue;
            }

            // Days before the first and after the last day with data are not part of the hospital's time series.
            $from = max($first, $hospital['delivered']->firstDay);
            $to = min($last, $hospital['delivered']->lastDay);
            $days = (int) $from->diff($to)->days + 1;
            $covered = $hospital['delivered']->coveredDays($from, $to);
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
        return [] === $this->hospitals ? null : min(array_map(static fn (array $hospital): \DateTimeImmutable => $hospital['delivered']->firstDay, $this->hospitals));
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
            $from = $hospital['delivered']->firstDay;
            $to = $hospital['delivered']->lastDay;
            if ($period->from instanceof \DateTimeImmutable) {
                $from = max($from, $period->from->setTime(0, 0));
            }
            if ($period->toExclusive instanceof \DateTimeImmutable) {
                $to = min($to, $period->toExclusive->modify('-1 microsecond')->setTime(0, 0));
            }
            if ($from <= $to && $hospital['delivered']->coveredDays($from, $to) < (int) $from->diff($to)->days + 1) {
                return true;
            }
        }

        return false;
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
}
