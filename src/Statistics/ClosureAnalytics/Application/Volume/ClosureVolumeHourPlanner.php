<?php

declare(strict_types=1);

namespace App\Statistics\ClosureAnalytics\Application\Volume;

/**
 * Plans hourly projection rows for one event, population and metric.
 * Counts and reference rates are supplied by the caller.
 */
final readonly class ClosureVolumeHourPlanner
{
    /**
     * Count series of a population and metric. Hospital counts double as the hospital-scope area.
     */
    public static function series(string $scope, int $specialityId, int $departmentId, ClosureVolumeMetricKind $metric): string
    {
        return match ($scope) {
            'speciality' => 's|'.$specialityId.'|'.$metric->value,
            'hospital' => 'h|'.$metric->value,
            default => 'd|'.$departmentId.'|'.$metric->value,
        };
    }

    public static function hospitalSeries(ClosureVolumeMetricKind $metric): string
    {
        return 'h|'.$metric->value;
    }

    /**
     * @param array<string, int|array<string, int>>                   $counts        "{series}" => hour => count, or flat partial keys "{series}|{start}|{end}"
     * @param array<string, ClosureVolumeRate>                        $areaRates     key "{weekday}|{hour}"
     * @param array<string, ClosureVolumeRate>                        $hospitalRates key "{weekday}|{hour}"
     * @param array<string, true>                                     $coveredDays
     * @param list<array{0: bool, 1: list<ClosureVolumeBucket>}>|null $ranges        {@see self::ranges()} of this anchor at the
     *                                                                               wall-clock $now, when the caller already has them
     *
     * @return list<ClosureVolumeHourDraft>
     */
    public function plan(
        ClosureVolumeAnchor $anchor,
        \DateTimeImmutable $now,
        array $counts,
        array $areaRates,
        array $hospitalRates,
        array $coveredDays,
        ClosureVolumeNeighbourIndex $neighbours,
        ?ClosureVolumeProvisionalReason $provisional,
        ?array $ranges = null,
    ): array {
        $now = ClosureVolumeClock::wall($now);
        $areaSeries = self::series($anchor->scope, $anchor->specialityId, $anchor->departmentId, $anchor->metric);
        $hospitalSeries = self::hospitalSeries($anchor->metric);
        $influencing = $neighbours->influencing($anchor, ClosureVolumeClock::hoursBefore($anchor->startsAt, ClosureVolumeReferenceConfig::CONTEXT_HOURS), ClosureVolumeClock::hoursAfter($anchor->endsAt, ClosureVolumeReferenceConfig::CONTEXT_HOURS));
        $drafts = [];
        foreach ($ranges ?? $this->ranges($anchor, $now) as [$inClosure, $buckets]) {
            foreach ($buckets as $bucket) {
                $rateKey = $bucket->weekday.'|'.$bucket->hour;
                $areaRate = $areaRates[$rateKey] ?? $this->missingRate();
                $hospitalRate = $hospitalRates[$rateKey] ?? $this->missingRate();
                $hourStart = $bucket->startKey();
                $covered = isset($coveredDays[substr($hourStart, 0, 10)]);
                $fullHour = '00:00' === substr($hourStart, 14, 5)
                    && $bucket->end->getTimestamp() === $bucket->start->getTimestamp() + 3600;
                $bucketKey = $hourStart.'|'.$bucket->endKey();

                $drafts[] = new ClosureVolumeHourDraft(
                    $anchor->eventId,
                    $anchor->hospitalId,
                    $anchor->scope,
                    $anchor->specialityId,
                    $anchor->departmentId,
                    $anchor->metric,
                    $bucket->start,
                    $bucket->end,
                    $inClosure,
                    $this->observed($covered, $counts, $areaSeries, $bucketKey, $fullHour, $hourStart),
                    $areaRate->expectedForSeconds($bucket->seconds),
                    $this->observed($covered, $counts, $hospitalSeries, $bucketKey, $fullHour, $hourStart),
                    $hospitalRate->expectedForSeconds($bucket->seconds),
                    $covered ? $bucket->seconds : 0,
                    $bucket->seconds,
                    $areaRate->slotCount,
                    $areaRate->blockedSlotCount,
                    $areaRate->assignmentCount,
                    $areaRate->mode->value,
                    $this->influenced($bucket, $inClosure, $influencing),
                    $this->quality($covered, $areaRate->mode)->value,
                    $anchor->relevance,
                    $anchor->closedDepartmentCount,
                    $provisional instanceof ClosureVolumeProvisionalReason,
                    $provisional,
                    $anchor->startsAt,
                );
            }
        }

        return $drafts;
    }

    /**
     * Context before the first segment, the segments, gaps between them and context after the last one.
     *
     * @return list<array{0: bool, 1: list<ClosureVolumeBucket>}>
     */
    public function ranges(ClosureVolumeAnchor $anchor, \DateTimeImmutable $now): array
    {
        $preStart = ClosureVolumeClock::hoursBefore($anchor->startsAt, ClosureVolumeReferenceConfig::CONTEXT_HOURS);
        if ($anchor->startsAt >= $now && $preStart >= $now) {
            return [];
        }

        $ranges = [];
        $preEnd = $anchor->startsAt < $now ? $anchor->startsAt : $now;
        if ($preStart < $preEnd) {
            $ranges[] = [false, $this->splitAtWindowEdges($preStart, $preEnd, $this->windowEdges($anchor->startsAt, '-'))];
        }

        $previousEnd = null;
        foreach ($anchor->segments as [$segmentStart, $segmentEnd]) {
            if (null !== $previousEnd && $previousEnd < $segmentStart) {
                $gapEnd = $segmentStart < $now ? $segmentStart : $now;
                if ($previousEnd < $gapEnd) {
                    $ranges[] = [false, ClosureVolumeClock::split($previousEnd, $gapEnd)];
                }
            }
            $duringEnd = $segmentEnd < $now ? $segmentEnd : $now;
            if ($segmentStart < $duringEnd) {
                $ranges[] = [true, ClosureVolumeClock::split($segmentStart, $duringEnd)];
            }
            $previousEnd = null === $previousEnd || $segmentEnd > $previousEnd ? $segmentEnd : $previousEnd;
        }

        if ($anchor->endsAt <= $now) {
            $postEnd = ClosureVolumeClock::hoursAfter($anchor->endsAt, ClosureVolumeReferenceConfig::CONTEXT_HOURS);
            if ($postEnd > $now) {
                $postEnd = $now;
            }
            if ($anchor->endsAt < $postEnd) {
                $ranges[] = [false, $this->splitAtWindowEdges($anchor->endsAt, $postEnd, $this->windowEdges($anchor->endsAt, '+'))];
            }
        }

        return $this->joinRepeatedHour($ranges);
    }

    /**
     * Keeps the repeated hour of the night the clocks go back in one bucket, as {@see ClosureVolumeClock::split()}
     * does within one range (#2301). A range boundary or window edge exactly at the start of the second pass
     * (02:00 CET) would otherwise start a second bucket with the same wall-clock start as the first pass (02:00 CEST),
     * and the projection grain holds one row per wall-clock start. Such a piece is added to the bucket of the first
     * pass, which keeps its range (in or out of the closure): no new bucket starts at 02:00 CET.
     *
     * @param list<array{0: bool, 1: list<ClosureVolumeBucket>}> $ranges
     *
     * @return list<array{0: bool, 1: list<ClosureVolumeBucket>}>
     */
    private function joinRepeatedHour(array $ranges): array
    {
        /** @var list<array{int, bool, ClosureVolumeBucket}> $pieces range index, in closure, bucket */
        $pieces = [];
        foreach ($ranges as $range => [$inClosure, $buckets]) {
            foreach ($buckets as $bucket) {
                $previous = array_key_last($pieces);
                if (null !== $previous) {
                    [$previousRange, $previousInClosure, $last] = $pieces[$previous];
                    if ($last->startKey() === $bucket->startKey() && $last->end == $bucket->start) {
                        $pieces[$previous] = [$previousRange, $previousInClosure, new ClosureVolumeBucket(
                            $last->start,
                            $bucket->end,
                            $last->weekday,
                            $last->hour,
                            $last->dayTimeBucket,
                            $last->seconds + $bucket->seconds,
                        )];

                        continue;
                    }
                }
                $pieces[] = [$range, $inClosure, $bucket];
            }
        }

        /** @var array<int, array{0: bool, 1: list<ClosureVolumeBucket>}> $joined */
        $joined = [];
        foreach ($pieces as [$range, $inClosure, $bucket]) {
            $joined[$range] ??= [$inClosure, []];
            $joined[$range][1][] = $bucket;
        }

        return array_values($joined);
    }

    /**
     * The edges of the 1 h and 3 h windows before the start ('-') or after the end ('+'); the 6 h window ends at the
     * edge of the context anyway (#1018).
     *
     * @return list<\DateTimeImmutable>
     */
    private function windowEdges(\DateTimeImmutable $at, string $sign): array
    {
        $edges = [];
        foreach (ClosureVolumeReferenceConfig::WINDOW_HOURS as $hours) {
            if ($hours < ClosureVolumeReferenceConfig::CONTEXT_HOURS) {
                $edges[] = '-' === $sign ? ClosureVolumeClock::hoursBefore($at, $hours) : ClosureVolumeClock::hoursAfter($at, $hours);
            }
        }

        return $edges;
    }

    /**
     * Clock-hour pieces of [$start, $end), also cut at the given window edges, so that every window of
     * {@see ClosureVolumeWindowAggregator} consists of whole pieces and counts its allocations exactly (#1018).
     *
     * @param list<\DateTimeImmutable> $edges
     *
     * @return list<ClosureVolumeBucket>
     */
    private function splitAtWindowEdges(\DateTimeImmutable $start, \DateTimeImmutable $end, array $edges): array
    {
        $cuts = array_values(array_filter($edges, static fn (\DateTimeImmutable $edge): bool => $edge > $start && $edge < $end));
        usort($cuts, static fn (\DateTimeImmutable $a, \DateTimeImmutable $b): int => $a <=> $b);

        $buckets = [];
        $cursor = $start;
        foreach ([...$cuts, $end] as $cut) {
            $buckets = [...$buckets, ...ClosureVolumeClock::split($cursor, $cut)];
            $cursor = $cut;
        }

        return $buckets;
    }

    /**
     * A partial interval is counted from its own timestamp range.
     * A full clock hour may use the pre-aggregated hour only when the bucket is that hour.
     * Seeing one partial does not zero another partial of the same clock hour.
     *
     * @param array<string, int|array<string, int>> $counts
     */
    private function observed(
        bool $covered,
        array $counts,
        string $series,
        string $bucketKey,
        bool $fullHour,
        string $hourStart,
    ): ?int {
        if (!$covered) {
            return null;
        }
        $flatKey = $series.'|'.$bucketKey;
        if (!$fullHour && isset($counts[$flatKey]) && \is_int($counts[$flatKey])) {
            return $counts[$flatKey];
        }
        if ($fullHour && isset($counts[$series][$hourStart])) {
            return $counts[$series][$hourStart];
        }
        if ($fullHour && isset($counts[$flatKey]) && \is_int($counts[$flatKey])) {
            return $counts[$flatKey];
        }

        return 0;
    }

    private function quality(bool $covered, ClosureVolumeReferenceMode $mode): ClosureVolumeQuality
    {
        if (!$covered) {
            return ClosureVolumeQuality::Incomplete;
        }

        return match ($mode) {
            ClosureVolumeReferenceMode::Insufficient => ClosureVolumeQuality::Insufficient,
            ClosureVolumeReferenceMode::DayTimeBucket => ClosureVolumeQuality::Limited,
            ClosureVolumeReferenceMode::WeekdayHour => ClosureVolumeQuality::Reliable,
        };
    }

    /**
     * A context hour is influenced when another event closes the same metric in the same population
     * ({@see ClosureVolumeNeighbourIndex::influencing()} already selected those closures).
     *
     * @param list<ClosureVolumeInterval> $influencing
     */
    private function influenced(ClosureVolumeBucket $bucket, bool $inClosure, array $influencing): bool
    {
        if ($inClosure) {
            return false;
        }

        return array_any($influencing, fn (ClosureVolumeInterval $neighbour): bool => $neighbour->startsAt < $bucket->end && $neighbour->endsAt > $bucket->start);
    }

    private function missingRate(): ClosureVolumeRate
    {
        return new ClosureVolumeRate(null, ClosureVolumeReferenceMode::Insufficient, 0, 0);
    }
}
