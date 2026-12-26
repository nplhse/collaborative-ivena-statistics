<?php

declare(strict_types=1);

namespace App\Statistics\Application\TimeSeries;

use App\Allocation\Application\DTO\MyHospitals\CoveredPeriod;
use App\Allocation\Application\DTO\MyHospitals\HospitalDataSnapshot;
use App\Allocation\Application\Hospital\MyHospitals\DataStatusFindingRules;

/**
 * The days for which a hospital delivered data, from the periods of its imports (#2997, #3004).
 */
final readonly class DeliveredPeriods
{
    /**
     * @param list<CoveredPeriod> $periods disjoint and sorted
     */
    private function __construct(
        public \DateTimeImmutable $firstDay,
        public \DateTimeImmutable $lastDay,
        private array $periods,
        private float $recordsPerDay,
    ) {
    }

    /**
     * @return self|null null when the hospital has neither imports with a known period nor allocations
     */
    public static function fromSnapshot(HospitalDataSnapshot $snapshot): ?self
    {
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
            return null;
        }

        $first = min($firsts);
        $last = max($lasts);
        $recordsPerDay = $snapshot->allocationCount / ((int) $first->diff($last)->days + 1);

        return new self($first, $last, self::bridged($periods, $recordsPerDay), $recordsPerDay);
    }

    /**
     * Days from $from to $to, both inclusive, that an import covers.
     */
    public function coveredDays(\DateTimeImmutable $from, \DateTimeImmutable $to): int
    {
        $days = 0;
        foreach ($this->periods as $period) {
            $start = max($period->firstDay, $from);
            $end = min($period->lastDay, $to);
            if ($end >= $start) {
                $days += (int) $start->diff($end)->days + 1;
            }
        }

        return $days;
    }

    /**
     * Whether imports cover all days from $from to $to, both inclusive. Days before the first and after the last import
     * count as missing by the same rule as the gaps between two imports, see {@see bridged()}.
     */
    public function covers(\DateTimeImmutable $from, \DateTimeImmutable $to): bool
    {
        foreach ($this->periods as $period) {
            if ($period->lastDay < $from || $period->firstDay > $to) {
                continue;
            }
            $before = $period->firstDay > $from ? (int) $from->diff($period->firstDay)->days : 0;
            $after = $period->lastDay < $to ? (int) $period->lastDay->diff($to)->days : 0;

            return $this->isShortGap($before) && $this->isShortGap($after);
        }

        return false;
    }

    private function isShortGap(int $days): bool
    {
        return $this->recordsPerDay * (float) $days < DataStatusFindingRules::DAY_GAP_MIN_EXPECTED_RECORDS;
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
}
