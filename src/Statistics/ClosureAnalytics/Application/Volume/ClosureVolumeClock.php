<?php

declare(strict_types=1);

namespace App\Statistics\ClosureAnalytics\Application\Volume;

use Symfony\Component\Clock\Clock;

/**
 * Splits half-open intervals on Europe/Berlin clock hours and measures epoch seconds.
 * Stored closure and allocation timestamps are naive wall-clock values.
 */
final class ClosureVolumeClock
{
    public const string TIMEZONE = 'Europe/Berlin';

    private static ?\DateTimeZone $zone = null;

    /**
     * A time zone object never changes, so one instance is shared; the rebuild asks for it millions of times.
     */
    public static function zone(): \DateTimeZone
    {
        return self::$zone ??= new \DateTimeZone(self::TIMEZONE);
    }

    public static function now(): \DateTimeImmutable
    {
        return Clock::get()->now()->setTimezone(self::zone());
    }

    /**
     * Reads the wall-clock time of the instant in Europe/Berlin. An instant that already is in Europe/Berlin is kept as
     * it is, so a computed instant in the first pass of the repeated hour (CEST) stays there (#2325); a naive wall
     * time in the repeated hour is read as CET.
     */
    public static function wall(\DateTimeImmutable $instant): \DateTimeImmutable
    {
        if (self::TIMEZONE === $instant->getTimezone()->getName()) {
            return $instant;
        }

        return new \DateTimeImmutable($instant->format('Y-m-d H:i:s'), self::zone());
    }

    /**
     * The instant the given number of elapsed hours earlier, in Europe/Berlin (#2325). Unlike
     * `modify('-6 hours')`, which can move 7 or 5 hours across the nights the clocks change, this is always exact.
     */
    public static function hoursBefore(\DateTimeImmutable $instant, int $hours): \DateTimeImmutable
    {
        return self::hoursAfter($instant, -$hours);
    }

    /**
     * The instant the given number of elapsed hours later, in Europe/Berlin (#2325).
     */
    public static function hoursAfter(\DateTimeImmutable $instant, int $hours): \DateTimeImmutable
    {
        return new \DateTimeImmutable('@'.(self::wall($instant)->getTimestamp() + $hours * 3600))->setTimezone(self::zone());
    }

    /**
     * Day-time buckets match allocation_stats_projection: night 0–5, morning 6–11, afternoon 12–17, evening 18–23.
     */
    public static function dayTimeBucket(int $hour): int
    {
        return match (true) {
            $hour < 6 => 1,
            $hour < 12 => 2,
            $hour < 18 => 3,
            default => 4,
        };
    }

    /**
     * Buckets are keyed by their wall-clock hour, like the stored timestamps. When the clocks go back,
     * the repeated hour (e.g. 02:00–03:00) is one bucket that measures both passes (up to 7200 seconds). Across
     * separate calls the planner joins the passes the same way ({@see ClosureVolumeHourPlanner::ranges()}, #2301).
     *
     * @return list<ClosureVolumeBucket>
     */
    public static function split(\DateTimeImmutable $start, \DateTimeImmutable $end): array
    {
        return iterator_to_array(self::buckets($start, $end), false);
    }

    /**
     * The buckets of split() one at a time, so long periods do not hold every hour in memory.
     *
     * @return \Generator<int, ClosureVolumeBucket>
     */
    public static function buckets(\DateTimeImmutable $start, \DateTimeImmutable $end): \Generator
    {
        $start = self::wall($start);
        $end = self::wall($end);
        if ($start >= $end) {
            return;
        }

        $previous = null;
        $cursor = $start->getTimestamp();
        $endTs = $end->getTimestamp();
        while ($cursor < $endTs) {
            $at = new \DateTimeImmutable('@'.$cursor)->setTimezone(self::zone());
            $secondsIntoHour = ((int) $at->format('i')) * 60 + (int) $at->format('s');
            $pieceEnd = min($endTs, $cursor + (3600 - $secondsIntoHour));
            if ($pieceEnd <= $cursor) {
                break;
            }
            $pieceEndAt = new \DateTimeImmutable('@'.$pieceEnd)->setTimezone(self::zone());
            $hour = (int) $at->format('G');
            if ($previous instanceof ClosureVolumeBucket && $previous->start->format('Y-m-d H') === $at->format('Y-m-d H')) {
                // Second pass of the repeated hour after the clocks went back.
                $previous = new ClosureVolumeBucket(
                    $previous->start,
                    $pieceEndAt,
                    $previous->weekday,
                    $previous->hour,
                    $previous->dayTimeBucket,
                    $previous->seconds + ($pieceEnd - $cursor),
                );
                $cursor = $pieceEnd;

                continue;
            }
            if ($previous instanceof ClosureVolumeBucket) {
                yield $previous;
            }
            $previous = new ClosureVolumeBucket(
                $at,
                $pieceEndAt,
                (int) $at->format('N'),
                $hour,
                self::dayTimeBucket($hour),
                $pieceEnd - $cursor,
            );
            $cursor = $pieceEnd;
        }
        if ($previous instanceof ClosureVolumeBucket) {
            yield $previous;
        }
    }

    public static function overlapSeconds(
        \DateTimeImmutable $start,
        \DateTimeImmutable $end,
        ?\DateTimeImmutable $from,
        ?\DateTimeImmutable $toExclusive,
    ): int {
        $start = self::wall($start);
        $end = self::wall($end);
        if ($from instanceof \DateTimeImmutable) {
            $bound = self::wall($from);
            if ($bound > $start) {
                $start = $bound;
            }
        }
        if ($toExclusive instanceof \DateTimeImmutable) {
            $bound = self::wall($toExclusive);
            if ($bound < $end) {
                $end = $bound;
            }
        }

        return max(0, $end->getTimestamp() - $start->getTimestamp());
    }
}
