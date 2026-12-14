<?php

declare(strict_types=1);

namespace App\Statistics\ClosureAnalytics\Application\Volume;

/**
 * Expected and observed hospital volume for a period, using the same reference rules as a closure.
 * Every calendar month of the period gets its own reference: the configured weeks before the month start and after
 * the month end (ADR 015, #1013), never later than now. The month itself stays out of its reference, like an event.
 */
final readonly class ClosureVolumeHospitalBaseline
{
    public function __construct(
        private ClosureVolumeReferenceConfig $config,
        private ClosureVolumeReferenceCalendar $calendar,
        private ClosureVolumeReferenceSelector $selector,
    ) {
    }

    /**
     * @param array<string, int>  $hourlyCounts key "{urgency}|{stratum}|Y-m-d H:00:00"
     * @param array<string, true> $coveredDays
     *
     * @return array{expected: ?float, observed: ?float, partial: bool}
     */
    public function measure(
        \DateTimeImmutable $from,
        \DateTimeImmutable $to,
        array $hourlyCounts,
        array $coveredDays,
        ClosureVolumeStratum $stratum,
    ): array {
        $from = ClosureVolumeClock::wall($from);
        $to = ClosureVolumeClock::wall($to);
        $now = ClosureVolumeClock::now();
        if ($to > $now) {
            $to = $now;
        }
        if ($from >= $to) {
            return ['expected' => null, 'observed' => null, 'partial' => false];
        }

        $urgencyCode = $stratum->urgencyCode();
        $urgencies = null === $urgencyCode ? [1, 2, 3] : [$urgencyCode];
        $storage = $stratum->storageStratum();
        $hourlyByUrgency = [];
        $expectedByUrgency = [];
        $observedByUrgency = [];
        foreach ($urgencies as $urgency) {
            $hourly = [];
            $prefix = $urgency.'|'.$storage.'|';
            foreach ($hourlyCounts as $key => $count) {
                if (str_starts_with($key, $prefix)) {
                    $hourly[substr($key, \strlen($prefix))] = $count;
                }
            }
            $hourlyByUrgency[$urgency] = $hourly;
            $expectedByUrgency[$urgency] = 0.0;
            $observedByUrgency[$urgency] = 0.0;
        }
        /** @var array<string, array<int, array<string, ClosureVolumeRate>>> $ratesByMonth */
        $ratesByMonth = [];
        $expectedKnown = false;
        $observedKnown = false;
        $partial = false;

        // One pass over the period: a period of several years has tens of thousands of hours.
        foreach (ClosureVolumeClock::buckets($from, $to) as $bucket) {
            $rateKey = $bucket->weekday.'|'.$bucket->hour;
            $month = $bucket->start->format('Y-m');
            $ratesByMonth[$month] ??= $this->monthRates($bucket->start, $urgencies, $hourlyByUrgency, $coveredDays, $now);
            $covered = isset($coveredDays[$bucket->start->format('Y-m-d')]);
            $hourKey = $bucket->start->format('Y-m-d H:00:00');
            foreach ($urgencies as $urgency) {
                $value = $ratesByMonth[$month][$urgency][$rateKey]->expectedForSeconds($bucket->seconds);
                if (null === $value) {
                    $partial = true;
                } else {
                    $expectedByUrgency[$urgency] += $value;
                    $expectedKnown = true;
                }
                if (!$covered) {
                    $partial = true;
                    continue;
                }
                $observedByUrgency[$urgency] += (float) ($hourlyByUrgency[$urgency][$hourKey] ?? 0) * ((float) $bucket->seconds / 3600.0);
                $observedKnown = true;
            }
        }

        return [
            'expected' => $expectedKnown ? array_sum($expectedByUrgency) : null,
            'observed' => $observedKnown ? array_sum($observedByUrgency) : null,
            'partial' => $partial,
        ];
    }

    /**
     * Rates per urgency for the calendar month that contains $at.
     *
     * @param list<int>                      $urgencies
     * @param array<int, array<string, int>> $hourlyByUrgency
     * @param array<string, true>            $coveredDays
     *
     * @return array<int, array<string, ClosureVolumeRate>>
     */
    private function monthRates(\DateTimeImmutable $at, array $urgencies, array $hourlyByUrgency, array $coveredDays, \DateTimeImmutable $now): array
    {
        $monthStart = $at->modify('first day of this month')->setTime(0, 0);
        $monthEnd = $monthStart->modify('+1 month');
        $window = $this->config->window;
        $rates = [];
        foreach ($urgencies as $urgency) {
            $hourly = $hourlyByUrgency[$urgency];
            $slots = $window->weeksBefore > 0
                ? $this->calendar->build($monthStart, $window->weeksBefore, $hourly, $coveredDays, [])
                : [];
            if ($window->weeksAfter > 0 && $monthEnd < $now) {
                $after = $this->calendar->build($monthEnd->modify(sprintf('+%d weeks', $window->weeksAfter)), $window->weeksAfter, $hourly, $coveredDays, []);
                foreach ($after as $slot) {
                    // Hours that have not ended yet are not a zero.
                    if ($slot->hourStart->modify('+1 hour') <= $now) {
                        $slots[] = $slot;
                    }
                }
            }
            $rates[$urgency] = $this->ratesForSlots($slots);
        }

        return $rates;
    }

    /**
     * The rate depends only on weekday and hour, so each of the 168 combinations is resolved once.
     *
     * @param list<ClosureVolumeReferenceSlot> $slots
     *
     * @return array<string, ClosureVolumeRate>
     */
    private function ratesForSlots(array $slots): array
    {
        $primaryCount = [];
        $primarySum = [];
        $fallbackCount = [];
        $fallbackSum = [];
        foreach ($slots as $slot) {
            $primary = $slot->weekday.'|'.$slot->hour;
            $primaryCount[$primary] = ($primaryCount[$primary] ?? 0) + 1;
            $primarySum[$primary] = ($primarySum[$primary] ?? 0) + $slot->count;
            $fallback = $slot->weekday.'|'.$slot->dayTimeBucket;
            $fallbackCount[$fallback] = ($fallbackCount[$fallback] ?? 0) + 1;
            $fallbackSum[$fallback] = ($fallbackSum[$fallback] ?? 0) + $slot->count;
        }

        $rates = [];
        for ($weekday = 1; $weekday <= 7; ++$weekday) {
            for ($hour = 0; $hour < 24; ++$hour) {
                $primary = $weekday.'|'.$hour;
                $fallback = $weekday.'|'.ClosureVolumeClock::dayTimeBucket($hour);
                $rates[$primary] = $this->selector->fromTallies(
                    $primaryCount[$primary] ?? 0,
                    $primarySum[$primary] ?? 0,
                    $fallbackCount[$fallback] ?? 0,
                    $fallbackSum[$fallback] ?? 0,
                );
            }
        }

        return $rates;
    }
}
