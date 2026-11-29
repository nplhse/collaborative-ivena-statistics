<?php

declare(strict_types=1);

namespace App\Statistics\ClosureAnalytics\Application\Volume;

use App\Statistics\ClosureAnalytics\Application\DTO\ClosureAnalyticsCriteria;
use App\Statistics\ClosureAnalytics\Infrastructure\Query\ClosureCoverageQuery;
use App\Statistics\ClosureAnalytics\Infrastructure\Query\ClosureVolumeProjectionQuery;

final readonly class ClosureVolumeReadModel
{
    public function __construct(
        private ClosureVolumeProjectionQuery $query,
        private ClosureVolumeBurdenAggregator $burdenAggregator,
        private ClosureVolumeHospitalBaseline $baseline,
        private ClosureVolumeWindowAggregator $windows,
        private ClosureVolumeChartFactory $charts,
        private ClosureVolumeReferenceConfig $config,
        private ClosureCoverageQuery $coverage,
    ) {
    }

    public function burden(ClosureAnalyticsCriteria $criteria, ClosureVolumeStratum $stratum): ClosureVolumeBurdenView
    {
        $hospitalIds = $this->hospitalIds($criteria);
        if ([] === $hospitalIds || !$this->query->hasRows($hospitalIds)) {
            return ClosureVolumeBurdenView::unavailable($stratum, $this->config->window, $this->config->minimumReferenceSlots);
        }

        $now = ClosureVolumeClock::now();
        $periodTo = $criteria->period->toExclusive;
        if (!$periodTo instanceof \DateTimeImmutable || $periodTo > $now) {
            $periodTo = $now;
        }
        $totals = $this->burdenAggregator->aggregate($this->burdenSlices($criteria, $stratum, $periodTo));
        $hospital = $this->hospitalExpected($hospitalIds, $criteria->period->from, $periodTo, $stratum);

        return new ClosureVolumeBurdenView(
            $stratum,
            true,
            $totals->observedArea,
            $totals->expectedArea,
            $totals->absoluteDeviation,
            $totals->relativeDeviation,
            $hospital['expected'],
            ClosureVolumeDeviation::share($totals->expectedArea, $hospital['expected']),
            $totals->partialReference || $hospital['partial'],
            $totals->partialObservation,
            $this->config->window,
            $this->config->minimumReferenceSlots,
        );
    }

    /**
     * Built one at a time: a scope can hold well over 100,000 closure hours.
     *
     * @return \Generator<int, ClosureVolumeBurdenSlice>
     */
    private function burdenSlices(ClosureAnalyticsCriteria $criteria, ClosureVolumeStratum $stratum, \DateTimeImmutable $periodTo): \Generator
    {
        foreach ($this->query->affectedRows($criteria, $stratum) as $row) {
            $start = new \DateTimeImmutable((string) $row['bucket_start']);
            $end = new \DateTimeImmutable((string) $row['bucket_end']);
            $overlap = ClosureVolumeClock::overlapSeconds($start, $end, $criteria->period->from, $periodTo);
            yield new ClosureVolumeBurdenSlice(
                (int) $row['hospital_id'],
                (int) $row['department_id'],
                (string) $row['metric_kind'],
                ClosureVolumeClock::wall($start)->format('Y-m-d H:i:s'),
                $this->nullableFloat($row['observed_area']),
                $this->nullableFloat($row['expected_area']),
                (int) $row['bucket_seconds'],
                $overlap,
                ClosureVolumeClock::wall(new \DateTimeImmutable((string) $row['reference_cutoff'])),
                (int) $row['speciality_id'],
            );
        }
    }

    public function detail(
        ClosureAnalyticsCriteria $criteria,
        int $eventId,
        int $hospitalId,
        ClosureVolumeStratum $stratum,
        ClosureVolumeSeriesScope $seriesScope = ClosureVolumeSeriesScope::Department,
    ): ClosureVolumeDetailView {
        $hospitalIds = $this->hospitalIds($criteria);
        $bounds = $this->query->eventMembers($eventId, $hospitalIds);
        $built = $this->query->hasRows($hospitalIds);
        $applicable = false;
        $wholeDepartment = false;
        $startsAt = null;
        $endsAt = null;
        $departmentIds = [];
        $affected = [];
        foreach ($bounds as $bound) {
            $applicable = $applicable || ClosureVolumePopulation::covers($bound['careLevel'], $stratum);
            $wholeDepartment = $wholeDepartment || 'other' === $bound['careLevel'];
            $departmentIds[] = $bound['departmentId'];
            $affected[$bound['departmentName']][$bound['careLevel']] = $bound['careLevel'];
            $startsAt = null === $startsAt || $bound['startsAt'] < $startsAt ? $bound['startsAt'] : $startsAt;
            $endsAt = null === $endsAt || $bound['endsAt'] > $endsAt ? $bound['endsAt'] : $endsAt;
        }
        $affectedDepartments = [];
        foreach ($affected as $name => $careLevels) {
            $affectedDepartments[] = ['name' => $name, 'careLevels' => array_values($careLevels)];
        }
        if (!$built || !$startsAt instanceof \DateTimeImmutable || !$endsAt instanceof \DateTimeImmutable) {
            return new ClosureVolumeDetailView(
                $stratum,
                $built,
                false,
                false,
                false,
                $wholeDepartment,
                null,
                [],
                $this->emptyChart(),
                [],
                null,
                $this->config->window,
                $this->config->minimumReferenceSlots,
                $affectedDepartments,
            );
        }

        $now = ClosureVolumeClock::now();
        $drafts = $applicable
            ? $this->dedupe($this->query->draftsForEvent($eventId, $hospitalIds, $stratum, $seriesScope))
            : [];
        $windowRows = $this->windows->aggregate($drafts, $startsAt, $endsAt, $now, $applicable);
        $during = null;
        foreach ($windowRows as $window) {
            if ('during' === $window->kind) {
                $during = $window;
            }
        }
        $comparison = $this->windows->comparison($windowRows);
        $contextStart = ClosureVolumeClock::wall($startsAt)->modify('-'.ClosureVolumeReferenceConfig::CONTEXT_HOURS.' hours');
        $contextEnd = ClosureVolumeClock::wall($endsAt)->modify('+'.ClosureVolumeReferenceConfig::CONTEXT_HOURS.' hours');

        $focus = ClosureVolumeChartFocus::around($startsAt, $endsAt, $now);
        $ongoing = ClosureVolumeClock::wall($endsAt) > $now;
        $chart = $this->charts->build($drafts, $focus);
        $chart['ongoing'] = $ongoing;
        $chart['barSeries'] = $this->charts->buildBarSeries(
            $this->dedupe($this->query->draftsForEventBarLayers($eventId, $hospitalIds, $seriesScope)),
            $focus,
        );
        if (ClosureVolumeSeriesScope::Department === $seriesScope && $applicable) {
            $referenceChart = $this->charts->build($this->dedupe($this->query->draftsForEvent(
                $eventId,
                $hospitalIds,
                $stratum,
                ClosureVolumeSeriesScope::Speciality,
            )), $focus);
            $chart['referenceAreaRatio'] = $referenceChart['areaRatio'];
        }

        return new ClosureVolumeDetailView(
            $stratum,
            true,
            $applicable,
            $this->extendsBeyond($criteria, $contextStart, $contextEnd),
            $ongoing,
            $wholeDepartment,
            $during,
            $windowRows,
            $chart,
            $this->query->otherClosures($hospitalId, $hospitalIds, $departmentIds, $eventId, $contextStart, $contextEnd),
            null === $comparison ? null : ['pre' => $comparison[0]->kind, 'post' => $comparison[1]->kind],
            $this->config->window,
            $this->config->minimumReferenceSlots,
            $affectedDepartments,
            ...$this->metricsByRelevance($eventId, $hospitalIds),
        );
    }

    /**
     * @param list<int> $hospitalIds
     *
     * @return array{closedMetrics: list<ClosureVolumeMetricKind>, comparisonMetrics: list<ClosureVolumeMetricKind>}
     */
    private function metricsByRelevance(int $eventId, array $hospitalIds): array
    {
        $relevance = $this->query->metricRelevance($eventId, $hospitalIds);
        $closed = [];
        $comparison = [];
        foreach (ClosureVolumeMetricKind::all() as $metric) {
            if (!isset($relevance[$metric->value])) {
                continue;
            }
            if ($relevance[$metric->value]) {
                $closed[] = $metric;
            } else {
                $comparison[] = $metric;
            }
        }

        return ['closedMetrics' => $closed, 'comparisonMetrics' => $comparison];
    }

    /**
     * @return list<int>
     */
    private function hospitalIds(ClosureAnalyticsCriteria $criteria): array
    {
        return $criteria->scope->hospitalIds ?? [];
    }

    /**
     * Expected volume of the hospitals in scope, only for the time they have closure data (#1013): the selected period
     * intersected with the coverage of their closure imports. Hospitals without closure data stay out.
     *
     * @param list<int> $hospitalIds
     *
     * @return array{expected: ?float, partial: bool}
     */
    private function hospitalExpected(array $hospitalIds, ?\DateTimeImmutable $from, \DateTimeImmutable $to, ClosureVolumeStratum $stratum): array
    {
        $to = ClosureVolumeClock::wall($to);
        $from = $from instanceof \DateTimeImmutable ? ClosureVolumeClock::wall($from) : null;
        $window = $this->config->window;

        $expected = 0.0;
        $known = false;
        $partial = false;
        // One hospital at a time, so only one hospital's hourly counts are held in memory.
        foreach ($hospitalIds as $hospitalId) {
            $ranges = $this->closureDataRanges($hospitalId, $from, $to);
            if ([] === $ranges) {
                continue;
            }
            // Every month takes its reference from the weeks around it (ClosureVolumeHospitalBaseline).
            $loadFrom = $ranges[0][0]->modify('first day of this month')->setTime(0, 0)->modify(sprintf('-%d weeks', $window->weeksBefore));
            $loadTo = $ranges[array_key_last($ranges)][1]->modify('first day of this month')->setTime(0, 0)
                ->modify('+1 month')->modify(sprintf('+%d weeks', $window->weeksAfter));
            $counts = [];
            $covered = [];
            foreach ($this->query->hospitalHours([$hospitalId], $loadFrom, $loadTo) as $row) {
                $hour = (string) $row['hour_start'];
                $covered[substr($hour, 0, 10)] = true;
                $counts[$row['urgency_code'].'|base|'.$hour] = (int) $row['base_count'];
                $counts[$row['urgency_code'].'|resus|'.$hour] = (int) $row['resus_count'];
                $counts[$row['urgency_code'].'|cathlab|'.$hour] = (int) $row['cathlab_count'];
            }
            $allocationCoverage = $this->coverage->allocations($hospitalId);
            if ($allocationCoverage instanceof ClosureCoverage) {
                // Export periods are authoritative, as in the projection: a covered day without allocations is a zero.
                $covered = $allocationCoverage->coveredDays($loadFrom, $loadTo);
            }
            foreach ($ranges as [$rangeFrom, $rangeTo]) {
                $measured = $this->baseline->measure($rangeFrom, $rangeTo, $counts, $covered, $stratum);
                if (null !== $measured['expected']) {
                    $expected += $measured['expected'];
                    $known = true;
                }
                $partial = $partial || $measured['partial'];
            }
        }

        return ['expected' => $known ? $expected : null, 'partial' => $partial];
    }

    /**
     * Closure data coverage of a hospital cut to [from, to). While a closure import has no derived export period,
     * the span of the hospital's closure events stands in for it.
     *
     * @return list<array{0: \DateTimeImmutable, 1: \DateTimeImmutable}>
     */
    private function closureDataRanges(int $hospitalId, ?\DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $coverage = $this->coverage->closures($hospitalId);
        $span = $coverage instanceof ClosureCoverage ? null : $this->query->closureEventSpan($hospitalId);
        $ranges = $coverage instanceof ClosureCoverage ? $coverage->ranges() : (null === $span ? [] : [$span]);
        $cut = [];
        foreach ($ranges as [$start, $end]) {
            $start = $from instanceof \DateTimeImmutable && $from > $start ? $from : $start;
            $end = $end > $to ? $to : $end;
            if ($start < $end) {
                $cut[] = [$start, $end];
            }
        }

        return $cut;
    }

    /**
     * @param list<ClosureVolumeHourDraft> $drafts
     *
     * @return list<ClosureVolumeHourDraft>
     */
    private function dedupe(array $drafts): array
    {
        /** @var array<string, ClosureVolumeHourDraft> $unique */
        $unique = [];
        foreach ($drafts as $draft) {
            $key = $draft->scope.'|'.$draft->specialityId.'|'.$draft->departmentId.'|'.$draft->metric->value.'|'.$draft->bucketStart->format('Y-m-d H:i:s');
            $existing = $unique[$key] ?? null;
            if (!$existing instanceof ClosureVolumeHourDraft || $draft->referenceCutoff < $existing->referenceCutoff) {
                $unique[$key] = $draft;
            }
        }

        return array_values($unique);
    }

    private function extendsBeyond(ClosureAnalyticsCriteria $criteria, \DateTimeImmutable $start, \DateTimeImmutable $end): bool
    {
        if ($criteria->period->from instanceof \DateTimeImmutable && $start < ClosureVolumeClock::wall($criteria->period->from)) {
            return true;
        }

        return $criteria->period->toExclusive instanceof \DateTimeImmutable
            && $end > ClosureVolumeClock::wall($criteria->period->toExclusive);
    }

    private function nullableFloat(int|string|null $value): ?float
    {
        if (null === $value || '' === $value) {
            return null;
        }

        return (float) $value;
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyChart(): array
    {
        return [
            'categories' => [],
            'starts' => [],
            'ends' => [],
            'observed' => [],
            'expected' => [],
            'areaRatio' => [],
            'hospitalRatio' => [],
            'influenced' => [],
            'closureBands' => [],
            'closureStartIndex' => null,
            'closureEndIndex' => null,
            'gapIndex' => null,
            'hiddenHours' => null,
            'ongoing' => false,
            'referenceAreaRatio' => null,
        ];
    }
}
