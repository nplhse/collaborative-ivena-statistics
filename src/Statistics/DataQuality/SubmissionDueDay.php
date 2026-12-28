<?php

declare(strict_types=1);

namespace App\Statistics\DataQuality;

use App\Allocation\Domain\Enum\SubmissionRhythm;

/**
 * The last day for which a hospital has to have delivered data by its submission rhythm (ADR 051, decision 6).
 */
final class SubmissionDueDay
{
    /**
     * The last day of the month, quarter or year before the previous one: on 6 December 2026 the 31 October 2026,
     * 30 June 2026 and 31 December 2024.
     */
    public static function endOfPeriodBeforeLast(SubmissionRhythm $rhythm, \DateTimeImmutable $today): \DateTimeImmutable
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
