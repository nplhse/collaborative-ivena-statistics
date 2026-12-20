<?php

declare(strict_types=1);

namespace App\Engagement\Application;

use App\Allocation\Domain\Enum\SubmissionRhythm;
use App\Engagement\Application\Dto\ReminderPeriod;

/**
 * The periods around a reminder's reporting period (#2101, ADR 051, R5), as keys in the format of ReminderPeriod:
 *
 * | Rhythm    | Trend chart                         | Import history                 |
 * |-----------|-------------------------------------|--------------------------------|
 * | monthly   | 12 months up to the upload month    | 12 months up to the upload month |
 * | quarterly | 8 quarters up to the upload quarter | 4 quarters up to the upload quarter |
 * | yearly    | the 12 months of the reporting year | 3 years up to the upload year  |
 *
 * Allocation counts and import statuses are read per month and folded into these keys.
 */
final class ReminderPeriodSeries
{
    /**
     * Start of the reporting period before the reporting period.
     */
    public static function previousReportingStart(ReminderPeriod $period): \DateTimeImmutable
    {
        return $period->reportingStart->modify('-'.self::step($period->rhythm));
    }

    /**
     * Start of the same reporting period a year earlier; null for a yearly rhythm, where it is the previous period.
     */
    public static function yearAgoReportingStart(ReminderPeriod $period): ?\DateTimeImmutable
    {
        return SubmissionRhythm::Yearly === $period->rhythm ? null : $period->reportingStart->modify('-1 year');
    }

    /**
     * @return array{start: \DateTimeImmutable, keys: list<string>, unit: string}
     */
    public static function chart(ReminderPeriod $period): array
    {
        return match ($period->rhythm) {
            SubmissionRhythm::Monthly => self::series($period->uploadStart->modify('-11 months'), 12, '1 month', 'month'),
            SubmissionRhythm::Quarterly => self::series($period->uploadStart->modify('-21 months'), 8, '3 months', 'quarter'),
            SubmissionRhythm::Yearly => self::series($period->reportingStart, 12, '1 month', 'month'),
        };
    }

    /**
     * @return array{start: \DateTimeImmutable, keys: list<string>, unit: string}
     */
    public static function importHistory(ReminderPeriod $period): array
    {
        return match ($period->rhythm) {
            SubmissionRhythm::Monthly => self::series($period->uploadStart->modify('-11 months'), 12, '1 month', 'month'),
            SubmissionRhythm::Quarterly => self::series($period->uploadStart->modify('-9 months'), 4, '3 months', 'quarter'),
            SubmissionRhythm::Yearly => self::series($period->uploadStart->modify('-2 years'), 3, '1 year', 'year'),
        };
    }

    /**
     * Months (`Y-m`) from $start (inclusive) to $end (exclusive).
     *
     * @return list<string>
     */
    public static function monthKeys(\DateTimeImmutable $start, \DateTimeImmutable $end): array
    {
        $keys = [];
        for ($cursor = $start; $cursor < $end; $cursor = $cursor->modify('+1 month')) {
            $keys[] = $cursor->format('Y-m');
        }

        return $keys;
    }

    /**
     * The period key (`month`, `quarter`, `year`) a month (`Y-m`) belongs to.
     */
    public static function keyOfMonth(string $unit, string $monthKey): string
    {
        [$year, $month] = array_map(intval(...), explode('-', $monthKey));

        return match ($unit) {
            'quarter' => \sprintf('%04d-Q%d', $year, intdiv($month - 1, 3) + 1),
            'year' => \sprintf('%04d', $year),
            default => \sprintf('%04d-%02d', $year, $month),
        };
    }

    /**
     * Sums monthly counts (`Y-m` => n) into period keys.
     *
     * @param array<string, int> $monthlyCounts
     *
     * @return array<string, int>
     */
    public static function sumByPeriod(string $unit, array $monthlyCounts): array
    {
        $sums = [];
        foreach ($monthlyCounts as $monthKey => $count) {
            $key = self::keyOfMonth($unit, $monthKey);
            $sums[$key] = ($sums[$key] ?? 0) + $count;
        }

        return $sums;
    }

    /**
     * Folds monthly import statuses into period keys: `success` when any month had a successful import, otherwise
     * `failed` when any had a failed one, otherwise `missing`.
     *
     * @param list<string>          $keys          period keys, in order
     * @param array<string, string> $monthlyStatus Y-m => success|failed|missing
     *
     * @return array<string, string>
     */
    public static function foldStatuses(string $unit, array $keys, array $monthlyStatus): array
    {
        $statuses = array_fill_keys($keys, 'missing');
        foreach ($monthlyStatus as $monthKey => $status) {
            $key = self::keyOfMonth($unit, $monthKey);
            if (!\array_key_exists($key, $statuses) || 'success' === $statuses[$key]) {
                continue;
            }

            if ('success' === $status || 'failed' === $status) {
                $statuses[$key] = $status;
            }
        }

        return $statuses;
    }

    private static function step(SubmissionRhythm $rhythm): string
    {
        return match ($rhythm) {
            SubmissionRhythm::Monthly => '1 month',
            SubmissionRhythm::Quarterly => '3 months',
            SubmissionRhythm::Yearly => '1 year',
        };
    }

    /**
     * @return array{start: \DateTimeImmutable, keys: list<string>, unit: string}
     */
    private static function series(\DateTimeImmutable $start, int $count, string $step, string $unit): array
    {
        $keys = [];
        $cursor = $start;
        for ($i = 0; $i < $count; ++$i) {
            $keys[] = self::keyOfMonth($unit, $cursor->format('Y-m'));
            $cursor = $cursor->modify('+'.$step);
        }

        return ['start' => $start, 'keys' => $keys, 'unit' => $unit];
    }

    /**
     * The first day of a period key (`Y-m`, `Y-Qn` or `Y`).
     */
    public static function startOfKey(string $unit, string $key): \DateTimeImmutable
    {
        $year = (int) substr($key, 0, 4);
        $month = match ($unit) {
            'quarter' => 3 * ((int) substr($key, 6, 1) - 1) + 1,
            'year' => 1,
            default => (int) substr($key, 5, 2),
        };

        return new \DateTimeImmutable(\sprintf('%04d-%02d-01', $year, $month));
    }

    /**
     * Longest run of periods without a successful import, from two periods on (#2138: it ends with its last missing
     * period, not with the success that closes it).
     *
     * @param array<string, string> $statuses period key => success|failed|missing
     * @param list<string>          $keys     period keys, in order
     *
     * @return array{length: int, from: string, to: string}|null
     */
    public static function longestGap(array $statuses, array $keys): ?array
    {
        $longest = 0;
        $gapStart = null;
        $gapEnd = null;
        $current = 0;
        $currentStart = null;
        $previousKey = null;

        foreach ($keys as $key) {
            if ('success' === ($statuses[$key] ?? 'missing')) {
                if ($current > $longest) {
                    $longest = $current;
                    $gapStart = $currentStart;
                    $gapEnd = $previousKey;
                }
                $current = 0;
                $currentStart = null;
                $previousKey = $key;

                continue;
            }
            if (0 === $current) {
                $currentStart = $key;
            }
            ++$current;
            $previousKey = $key;
        }

        if ($current > $longest) {
            $longest = $current;
            $gapStart = $currentStart;
            $gapEnd = $previousKey;
        }

        if ($longest < 2 || null === $gapStart || null === $gapEnd) {
            return null;
        }

        return ['length' => $longest, 'from' => $gapStart, 'to' => $gapEnd];
    }

    /**
     * Average change per period over the last six values, in percent of the first of them; 0 without a base.
     *
     * @param list<int> $values
     */
    public static function averageChangePercent(array $values): float
    {
        $recent = \array_slice($values, -6);
        if (\count($recent) < 2) {
            return 0.0;
        }

        $first = (float) $recent[0];
        $last = (float) $recent[\count($recent) - 1];
        if ($first <= 0.0) {
            return 0.0;
        }

        return (($last - $first) / $first * 100.0) / (float) max(1, \count($recent) - 1);
    }
}
