<?php

declare(strict_types=1);

namespace App\Statistics\AnalysisExplorer\Application;

use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDimensionGrain;
use App\Statistics\Application\DTO\StatisticsPeriodBounds;

/**
 * The periods of a chronological time axis (#2997). Bucket keys are those of the {@see
 * \App\Statistics\GenericAnalysis\Registry\DimensionRegistry}: `YYYY-MM-DD`, `YYYYWW` with the ISO week year, `YYYYMM`,
 * `YYYYQ` and `YYYY`.
 */
final class ExplorerChronologicalAxis
{
    /**
     * Every period from the start of the selection to its end, at the latest the running period. An open selection
     * starts with the first observed period.
     *
     * @param non-empty-list<string> $observedKeys
     *
     * @return list<string>
     */
    public static function keys(AnalysisDimensionGrain $grain, StatisticsPeriodBounds $bounds, array $observedKeys, \DateTimeImmutable $now): array
    {
        $from = $bounds->from instanceof \DateTimeImmutable && $bounds->toExclusive instanceof \DateTimeImmutable
            ? $bounds->from
            : self::firstDay($grain, min($observedKeys));
        $last = $bounds->toExclusive instanceof \DateTimeImmutable && $bounds->toExclusive <= $now
            ? $bounds->toExclusive->modify('-1 microsecond')
            : $now;

        $keys = [];
        for ($start = self::startOf($grain, $from); $start <= $last; $start = self::next($grain, $start)) {
            $keys[] = self::keyOf($grain, $start);
        }

        return $keys;
    }

    /**
     * The buckets of a seasonal axis in the order of the year: the parts of the year that the selection contains, or the
     * whole year when the selection is open. Week 53 is only shown when it was observed, because few years have it.
     *
     * @param list<string> $observedKeys
     *
     * @return list<string>
     */
    public static function seasonalKeys(AnalysisDimensionGrain $grain, StatisticsPeriodBounds $bounds, array $observedKeys, \DateTimeImmutable $now): array
    {
        if ($bounds->from instanceof \DateTimeImmutable && $bounds->toExclusive instanceof \DateTimeImmutable) {
            $chronological = $grain->chronological();
            $parts = array_map(self::seasonalKey(...), self::keys($chronological, $bounds, [self::keyOf($chronological, $bounds->from)], $now));
        } else {
            $parts = array_map(strval(...), range(1, match ($grain) {
                AnalysisDimensionGrain::Quarter => 4,
                AnalysisDimensionGrain::Month => 12,
                default => 52,
            }));
        }

        $keys = array_map(intval(...), [...$parts, ...$observedKeys]);
        sort($keys);

        return array_map(strval(...), array_values(array_unique($keys)));
    }

    /**
     * The part of the year of a period: `202412` belongs to `12`.
     */
    public static function seasonalKey(string $chronologicalKey): string
    {
        return (string) (int) substr($chronologicalKey, 4);
    }

    public static function firstDay(AnalysisDimensionGrain $grain, string $key): \DateTimeImmutable
    {
        $year = (int) substr($key, 0, 4);
        $part = (int) substr($key, 4);

        return match ($grain) {
            AnalysisDimensionGrain::Day => new \DateTimeImmutable($key),
            AnalysisDimensionGrain::CalendarWeek => new \DateTimeImmutable(sprintf('%04d-W%02d', $year, $part)),
            AnalysisDimensionGrain::CalendarMonth => new \DateTimeImmutable(sprintf('%04d-%02d-01', $year, $part)),
            AnalysisDimensionGrain::CalendarQuarter => new \DateTimeImmutable(sprintf('%04d-%02d-01', $year, 3 * $part - 2)),
            AnalysisDimensionGrain::Year => new \DateTimeImmutable(sprintf('%04d-01-01', $year)),
            default => throw self::notChronological($grain),
        };
    }

    public static function next(AnalysisDimensionGrain $grain, \DateTimeImmutable $start): \DateTimeImmutable
    {
        return $start->modify(match ($grain) {
            AnalysisDimensionGrain::Day => '+1 day',
            AnalysisDimensionGrain::CalendarWeek => '+1 week',
            AnalysisDimensionGrain::CalendarMonth => '+1 month',
            AnalysisDimensionGrain::CalendarQuarter => '+3 months',
            AnalysisDimensionGrain::Year => '+1 year',
            default => throw self::notChronological($grain),
        });
    }

    private static function startOf(AnalysisDimensionGrain $grain, \DateTimeImmutable $day): \DateTimeImmutable
    {
        return self::firstDay($grain, self::keyOf($grain, $day));
    }

    public static function keyOf(AnalysisDimensionGrain $grain, \DateTimeImmutable $day): string
    {
        return match ($grain) {
            AnalysisDimensionGrain::Day => $day->format('Y-m-d'),
            AnalysisDimensionGrain::CalendarWeek => $day->format('oW'),
            AnalysisDimensionGrain::CalendarMonth => $day->format('Ym'),
            AnalysisDimensionGrain::CalendarQuarter => $day->format('Y').(int) ceil((int) $day->format('n') / 3),
            AnalysisDimensionGrain::Year => $day->format('Y'),
            default => throw self::notChronological($grain),
        };
    }

    private static function notChronological(AnalysisDimensionGrain $grain): \LogicException
    {
        return new \LogicException(sprintf('"%s" is not a chronological unit.', $grain->value));
    }
}
