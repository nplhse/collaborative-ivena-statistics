<?php

declare(strict_types=1);

namespace App\Engagement\Application;

use App\Allocation\Domain\Enum\SubmissionRhythm;
use App\Engagement\Application\Dto\ReminderPeriod;

/**
 * The periods around a reminder's reporting period (#2101, ADR 050, R5), as keys in the format of ReminderPeriod:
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
}
