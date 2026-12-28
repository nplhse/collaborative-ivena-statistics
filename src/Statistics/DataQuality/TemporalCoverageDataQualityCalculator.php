<?php

declare(strict_types=1);

namespace App\Statistics\DataQuality;

use App\Allocation\Application\DTO\MyHospitals\HospitalDataSnapshot;
use App\Allocation\Domain\Enum\SubmissionRhythm;
use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Application\TimeSeries\DeliveredPeriods;
use App\Statistics\DataQuality\Dto\TemporalCoverageResult;

/**
 * For which part of the period the hospitals delivered data (#3004). It does not show that every case was delivered.
 *
 * Each hospital counts all days of the period up to the last day that is due by its submission rhythm, also the days
 * before it joined. Without a start, the period starts with the first data of any of the hospitals.
 */
final class TemporalCoverageDataQualityCalculator
{
    /**
     * @param array<int, HospitalDataSnapshot> $snapshots hospital id => data status of a hospital with data in the period
     * @param array<int, SubmissionRhythm>     $rhythms   hospital id => chosen rhythm; missing means not chosen
     */
    public function calculate(array $snapshots, StatisticsPeriodBounds $period, \DateTimeImmutable $now, array $rhythms = []): TemporalCoverageResult
    {
        $delivered = array_filter(array_map(DeliveredPeriods::fromSnapshot(...), $snapshots));
        $start = $period->from?->setTime(0, 0);
        if (!$start instanceof \DateTimeImmutable && [] !== $delivered) {
            $start = min(array_map(static fn (DeliveredPeriods $periods): \DateTimeImmutable => $periods->firstDay, $delivered));
        }

        $coveredDays = 0;
        $dueDays = 0;
        foreach (array_keys($snapshots) as $hospitalId) {
            $end = SubmissionDueDay::endOfPeriodBeforeLast($rhythms[$hospitalId] ?? SubmissionRhythm::Monthly, $now->setTime(0, 0));
            if ($period->toExclusive instanceof \DateTimeImmutable) {
                $end = min($end, $period->toExclusive->setTime(0, 0)->modify('-1 day'));
            }
            if (!$start instanceof \DateTimeImmutable || $end < $start) {
                continue;
            }

            $dueDays += (int) $start->diff($end)->days + 1;
            $coveredDays += isset($delivered[$hospitalId]) ? $delivered[$hospitalId]->coveredDays($start, $end) : 0;
        }

        return new TemporalCoverageResult(
            $dueDays > 0 ? DataQualityLevel::fromTemporalCoverageRatio($coveredDays / $dueDays) : null,
            $coveredDays,
            $dueDays,
        );
    }
}
