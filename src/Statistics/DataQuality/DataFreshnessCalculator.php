<?php

declare(strict_types=1);

namespace App\Statistics\DataQuality;

use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\DataQuality\Dto\DataFreshnessResult;

/**
 * Which hospitals with data in the period stop before its end (#578).
 *
 * A finished period is checked against its last day. A period that reaches today (running month, last 12 months, all
 * time) is checked against the last day of the month before last: hospitals often upload the previous month in the
 * first days of the next, so the previous month may still be missing, the one before it may not.
 */
final class DataFreshnessCalculator
{
    /**
     * @param array<int, \DateTimeImmutable> $lastDays      hospital id => last day with data
     * @param array<int, string>             $hospitalNames
     */
    public function calculate(array $lastDays, array $hospitalNames, StatisticsPeriodBounds $period, \DateTimeImmutable $now): DataFreshnessResult
    {
        $today = $now->setTime(0, 0);
        $end = $period->toExclusive;
        $runningPeriod = !$end instanceof \DateTimeImmutable || $end > $today;
        $referenceDay = $end instanceof \DateTimeImmutable && !$runningPeriod
            ? $end->setTime(0, 0)->modify('-1 day')
            : $today->modify('first day of previous month')->modify('-1 day');

        $stale = [];
        foreach ($lastDays as $hospitalId => $lastDay) {
            if ($lastDay < $referenceDay) {
                $stale[] = ['id' => $hospitalId, 'name' => $hospitalNames[$hospitalId] ?? '#'.$hospitalId, 'lastDay' => $lastDay];
            }
        }

        usort($stale, static fn (array $a, array $b): int => [$a['lastDay'], $a['name']] <=> [$b['lastDay'], $b['name']]);

        return new DataFreshnessResult($referenceDay, $runningPeriod, \count($lastDays), $stale);
    }
}
