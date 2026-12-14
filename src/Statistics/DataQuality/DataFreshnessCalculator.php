<?php

declare(strict_types=1);

namespace App\Statistics\DataQuality;

use App\Allocation\Domain\Enum\SubmissionRhythm;
use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\DataQuality\Dto\DataFreshnessResult;

/**
 * Which hospitals with data in the period stop before its end (#578).
 *
 * A finished period is checked against its last day, for every hospital. A period that reaches today (running month,
 * last 12 months, all time) is checked per hospital against the end of the period before last of its chosen submission
 * rhythm (ADR 051): a hospital imports a month, quarter or year after it has ended, so the last one may still be
 * missing, the one before it may not. Without a chosen rhythm the monthly rule applies.
 */
final class DataFreshnessCalculator
{
    /**
     * @param array<int, \DateTimeImmutable> $lastDays      hospital id => last day with data
     * @param array<int, string>             $hospitalNames
     * @param array<int, SubmissionRhythm>   $rhythms       hospital id => chosen rhythm; missing means not chosen
     */
    public function calculate(
        array $lastDays,
        array $hospitalNames,
        StatisticsPeriodBounds $period,
        \DateTimeImmutable $now,
        array $rhythms = [],
    ): DataFreshnessResult {
        $today = $now->setTime(0, 0);
        $end = $period->toExclusive;
        $runningPeriod = !$end instanceof \DateTimeImmutable || $end > $today;

        $rhythmReferenceDays = [];
        foreach (SubmissionRhythm::cases() as $rhythm) {
            $rhythmReferenceDays[$rhythm->value] = $end instanceof \DateTimeImmutable && !$runningPeriod
                ? $end->setTime(0, 0)->modify('-1 day')
                : $this->endOfPeriodBeforeLast($rhythm, $today);
        }

        $stale = [];
        $followsRhythms = false;
        foreach ($lastDays as $hospitalId => $lastDay) {
            $rhythm = $rhythms[$hospitalId] ?? SubmissionRhythm::Monthly;
            $followsRhythms = $followsRhythms || SubmissionRhythm::Monthly !== $rhythm;
            $referenceDay = $rhythmReferenceDays[$rhythm->value];
            if ($lastDay < $referenceDay) {
                $stale[] = [
                    'id' => $hospitalId,
                    'name' => $hospitalNames[$hospitalId] ?? '#'.$hospitalId,
                    'lastDay' => $lastDay,
                    'rhythm' => $rhythm->value,
                    'referenceDay' => $referenceDay,
                ];
            }
        }

        usort($stale, static fn (array $a, array $b): int => [$a['lastDay'], $a['name']] <=> [$b['lastDay'], $b['name']]);

        return new DataFreshnessResult(
            $rhythmReferenceDays[SubmissionRhythm::Monthly->value],
            $runningPeriod,
            \count($lastDays),
            $stale,
            $runningPeriod && $followsRhythms ? $rhythmReferenceDays : [],
        );
    }

    /**
     * The last day of the month, quarter or year before the previous one: on 6 December 2026 the 31 October 2026,
     * 30 June 2026 and 31 December 2024.
     */
    private function endOfPeriodBeforeLast(SubmissionRhythm $rhythm, \DateTimeImmutable $today): \DateTimeImmutable
    {
        $year = (int) $today->format('Y');
        $month = (int) $today->format('n');

        $startOfCurrent = match ($rhythm) {
            SubmissionRhythm::Monthly => $today->setDate($year, $month, 1),
            SubmissionRhythm::Quarterly => $today->setDate($year, intdiv($month - 1, 3) * 3 + 1, 1),
            SubmissionRhythm::Yearly => $today->setDate($year, 1, 1),
        };
        $startOfPrevious = match ($rhythm) {
            SubmissionRhythm::Monthly => $startOfCurrent->modify('-1 month'),
            SubmissionRhythm::Quarterly => $startOfCurrent->modify('-3 months'),
            SubmissionRhythm::Yearly => $startOfCurrent->modify('-1 year'),
        };

        return $startOfPrevious->modify('-1 day');
    }
}
