<?php

declare(strict_types=1);

namespace App\Statistics\Application\IndicationDashboard;

use App\Allocation\Domain\Enum\AllocationGender;
use App\Statistics\Application\CellSuppression\CellSuppressionContext;
use App\Statistics\Application\CellSuppression\CellSuppressionLabel;
use App\Statistics\Application\CellSuppression\CellSuppressionReason;
use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Application\IndicationDashboard\DTO\IndicationChartSeries;
use App\Statistics\Application\IndicationDashboard\DTO\IndicationDistributionRow;
use App\Statistics\Application\IndicationDashboard\DTO\IndicationHeatmapData;
use App\Statistics\Application\IndicationDashboard\DTO\IndicationSummaryDeck;
use App\Statistics\Application\IndicationDashboard\DTO\IndicationSummarySegment;
use App\Statistics\Application\Mapping\AllocationStatsDayTimeBucketProjectionCode;
use App\Statistics\Application\Mapping\AllocationStatsGenderProjectionCode;
use App\Statistics\Application\Mapping\AllocationStatsShiftBucketProjectionCode;
use App\Statistics\Application\Mapping\AllocationStatsUrgencyProjectionCode;
use App\Statistics\Application\Mapping\StatisticsAgeGroupBucketSql;
use App\Statistics\Application\TimeSeries\TimeSeriesAxisFiller;
use App\Statistics\Application\TimeSeries\TimeSeriesDataLevel;
use App\Statistics\Application\TimeSeries\TimeSeriesDataLevelMap;
use App\Statistics\Application\TimeSeries\TimeSeriesGrain;
use App\Statistics\Infrastructure\Query\IndicationDashboard\Dto\IndicationDashboardMetricsRow;
use Psr\Clock\ClockInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class IndicationDashboardAssembler
{
    /** @var list<string> */
    private const array TRANSPORT_TIME_BUCKET_KEYS = [
        'under_10',
        '10_20',
        '20_30',
        '30_40',
        '40_50',
        '50_60',
        'over_60',
    ];

    /** @var list<int> */
    private const array ISO_WEEKDAYS = [1, 2, 3, 4, 5, 6, 7];

    /** @var array<string, string> */
    private const array GENDER_BAR_CLASSES = [
        'M' => 'bg-primary',
        'F' => 'bg-pink',
        'X' => 'bg-purple',
    ];

    /** @var array<int, string> */
    private const array URGENCY_BAR_CLASSES = [
        1 => 'bg-red',
        2 => 'bg-yellow',
        3 => 'bg-green',
    ];

    public function __construct(
        private TranslatorInterface $translator,
        private ClockInterface $clock,
        private CellSuppressionLabel $cellSuppressionLabel,
    ) {
    }

    /**
     * @param list<array{year:int,month:int,day?:int,count:int}> $rows
     */
    public function buildTimeSeries(
        array $rows,
        TimeSeriesGrain $grain = TimeSeriesGrain::Month,
        ?StatisticsPeriodBounds $bounds = null,
        ?\DateTimeImmutable $now = null,
        ?CellSuppressionContext $cells = null,
        ?TimeSeriesDataLevelMap $levels = null,
    ): IndicationChartSeries {
        $countsByKey = [];
        foreach ($rows as $row) {
            $countsByKey[TimeSeriesAxisFiller::isoKeyFromRow($row, $grain)] = $row['count'];
        }

        if (!$bounds instanceof StatisticsPeriodBounds) {
            $labels = [];
            $values = [];
            foreach ($countsByKey as $key => $count) {
                $labels[] = $key;
                $values[] = $count;
            }

            return $this->suppressSeries($labels, $values, $cells);
        }

        $filled = TimeSeriesAxisFiller::fill($grain, $bounds, $countsByKey, $now ?? $this->clock->now());
        $labels = [];
        $values = [];
        $pointLevels = [];
        foreach ($filled as $point) {
            $level = $levels?->level($point['key']) ?? TimeSeriesDataLevel::Complete;
            $labels[] = $point['key'];
            // #2997: a point without data is a gap, not a zero.
            $values[] = TimeSeriesDataLevel::Missing === $level ? null : $point['count'];
            $pointLevels[] = $level->value;
        }

        $series = $this->suppressSeries($labels, $values, $cells);

        return $levels instanceof TimeSeriesDataLevelMap
            ? new IndicationChartSeries($series->labels, $series->values, $series->suppressedLabels, $pointLevels)
            : $series;
    }

    /**
     * #1858: the points of a time series add up to the total, so they are one partition.
     *
     * @param list<string>   $labels
     * @param list<int|null> $values null for a point without data (#2997), which is not a cell
     */
    private function suppressSeries(array $labels, array $values, ?CellSuppressionContext $cells): IndicationChartSeries
    {
        if (!$cells instanceof CellSuppressionContext || !$cells->isActive()) {
            return new IndicationChartSeries($labels, $values);
        }

        $cases = [];
        foreach ($labels as $index => $label) {
            if (null !== $values[$index]) {
                $cases['time_series.'.$label] = $values[$index];
            }
        }
        $hidden = $cells->partition($cases);

        $shown = [];
        $suppressedLabels = [];
        foreach ($labels as $index => $label) {
            $reason = $hidden['time_series.'.$label] ?? null;
            $shown[] = $reason instanceof CellSuppressionReason ? null : $values[$index];
            $suppressedLabels[] = $reason instanceof CellSuppressionReason ? $this->cellSuppressionLabel->label($reason) : null;
        }

        return new IndicationChartSeries($labels, $shown, $suppressedLabels);
    }

    /**
     * @param list<array{age:int,count:int}> $histogramRows
     */
    public function buildAgeHistogram(array $histogramRows): IndicationChartSeries
    {
        $labels = [];
        $values = [];

        foreach ($histogramRows as $row) {
            $labels[] = (string) $row['age'];
            $values[] = $row['count'];
        }

        return new IndicationChartSeries($labels, $values);
    }

    /**
     * @param array{male:int,female:int,other:int,unknown:int} $genderCounts
     */
    public function buildSummaryDeck(array $genderCounts, IndicationDashboardMetricsRow $metrics, ?CellSuppressionContext $cells = null): IndicationSummaryDeck
    {
        $total = $metrics->totalIndication;

        $totalHidden = $cells?->reason('total', $total);

        return new IndicationSummaryDeck(
            $total,
            $this->buildGenderSegments($genderCounts, $total, $cells),
            $this->buildUrgencySegments($metrics, $cells),
            $totalHidden instanceof CellSuppressionReason ? $this->cellSuppressionLabel->label($totalHidden) : null,
        );
    }

    /**
     * @param array{male:int,female:int,other:int,unknown:int} $genderCounts
     *
     * @return list<IndicationSummarySegment>
     */
    public function buildGenderSegments(array $genderCounts, int $total, ?CellSuppressionContext $cells = null): array
    {
        $codeCounts = [
            'M' => $genderCounts['male'],
            'F' => $genderCounts['female'],
            'X' => $genderCounts['other'],
        ];

        $hidden = $this->hiddenCells($cells, [
            'gender.male' => $codeCounts['M'],
            'gender.female' => $codeCounts['F'],
            'gender.other' => $codeCounts['X'],
        ], true);
        $keys = ['M' => 'gender.male', 'F' => 'gender.female', 'X' => 'gender.other'];

        $segments = [];
        foreach (AllocationGender::cases() as $case) {
            $count = $codeCounts[$case->value] ?? 0;
            $segments[] = $this->segment(
                self::GENDER_BAR_CLASSES[$case->value] ?? 'bg-secondary',
                $case->label(),
                $count,
                $total,
                $hidden[$keys[$case->value]] ?? null,
            );
        }

        return $segments;
    }

    /**
     * @return list<IndicationSummarySegment>
     */
    public function buildUrgencySegments(IndicationDashboardMetricsRow $metrics, ?CellSuppressionContext $cells = null): array
    {
        $total = $metrics->totalIndication;
        $counts = [
            AllocationStatsUrgencyProjectionCode::Emergency->value => $metrics->urgencyEmergencyIndication,
            AllocationStatsUrgencyProjectionCode::Inpatient->value => $metrics->urgencyInpatientIndication,
            AllocationStatsUrgencyProjectionCode::Outpatient->value => $metrics->urgencyOutpatientIndication,
        ];
        $keys = [
            AllocationStatsUrgencyProjectionCode::Emergency->value => 'urgency_emergency',
            AllocationStatsUrgencyProjectionCode::Inpatient->value => 'urgency_inpatient',
            AllocationStatsUrgencyProjectionCode::Outpatient->value => 'urgency_outpatient',
        ];
        $hidden = $this->hiddenCells($cells, array_combine(array_values($keys), array_values($counts)), true);

        $segments = [];
        foreach (AllocationStatsUrgencyProjectionCode::cases() as $code) {
            $segments[] = $this->segment(
                self::URGENCY_BAR_CLASSES[$code->value] ?? 'bg-secondary',
                $code->labelTranslationKey(),
                $counts[$code->value] ?? 0,
                $total,
                $hidden[$keys[$code->value]] ?? null,
            );
        }

        return $segments;
    }

    /**
     * @param array<string, int> $ageGroupCounts
     *
     * @return list<IndicationDistributionRow>
     */
    public function buildAgeGroupDistribution(array $ageGroupCounts, ?CellSuppressionContext $cells = null): array
    {
        $counts = [];
        foreach (StatisticsAgeGroupBucketSql::DISPLAY_BUCKET_KEYS as $key) {
            $counts['age_group.'.$key] = $ageGroupCounts[$key] ?? 0;
        }
        $hidden = $this->hiddenCells($cells, $counts, true);
        // #1795: shares of the cases with an age; cases without one are left out of numerator and denominator.
        $withAge = array_sum($counts);

        $rows = [];
        foreach (StatisticsAgeGroupBucketSql::DISPLAY_BUCKET_KEYS as $key) {
            $rows[] = $this->distributionRow('stats.indication.age_group.'.$key, $counts['age_group.'.$key], $withAge, $hidden['age_group.'.$key] ?? null);
        }

        return $rows;
    }

    /**
     * @param array{male:int,female:int,other:int,unknown:int} $genderCounts
     *
     * @return list<IndicationDistributionRow>
     */
    public function buildGenderDistribution(array $genderCounts, int $total): array
    {
        return [
            $this->distributionRow(AllocationStatsGenderProjectionCode::Male->labelTranslationKey(), $genderCounts['male'], $total),
            $this->distributionRow(AllocationStatsGenderProjectionCode::Female->labelTranslationKey(), $genderCounts['female'], $total),
            $this->distributionRow(AllocationStatsGenderProjectionCode::Other->labelTranslationKey(), $genderCounts['other'], $total),
            $this->distributionRow('stats.indication.gender.unknown', $genderCounts['unknown'], $total),
        ];
    }

    /**
     * @return list<IndicationDistributionRow>
     */
    public function buildUrgencyDistribution(IndicationDashboardMetricsRow $metrics): array
    {
        $total = $metrics->totalIndication;

        return [
            $this->distributionRow(AllocationStatsUrgencyProjectionCode::Emergency->labelTranslationKey(), $metrics->urgencyEmergencyIndication, $total),
            $this->distributionRow(AllocationStatsUrgencyProjectionCode::Inpatient->labelTranslationKey(), $metrics->urgencyInpatientIndication, $total),
            $this->distributionRow(AllocationStatsUrgencyProjectionCode::Outpatient->labelTranslationKey(), $metrics->urgencyOutpatientIndication, $total),
        ];
    }

    /**
     * @param array<string, int> $transportTimeBucketCounts
     *
     * @return list<IndicationDistributionRow>
     */
    public function buildTransportTimeDistribution(array $transportTimeBucketCounts, int $total, ?CellSuppressionContext $cells = null): array
    {
        $counts = [];
        foreach (self::TRANSPORT_TIME_BUCKET_KEYS as $key) {
            $counts['transport_time.'.$key] = $transportTimeBucketCounts[$key] ?? 0;
        }
        $hidden = $this->hiddenCells($cells, $counts, true);

        $rows = [];
        foreach (self::TRANSPORT_TIME_BUCKET_KEYS as $key) {
            $rows[] = $this->distributionRow('statistics.distribution.transport_time_bucket.'.$key, $counts['transport_time.'.$key], $total, $hidden['transport_time.'.$key] ?? null);
        }

        return $rows;
    }

    /**
     * @return list<IndicationDistributionRow>
     */
    public function buildTransportDistribution(IndicationDashboardMetricsRow $metrics, ?CellSuppressionContext $cells = null): array
    {
        $total = $metrics->totalIndication;
        $hidden = $this->hiddenCells($cells, [
            'ground_transport' => $metrics->groundTransportIndication,
            'air_transport' => $metrics->airTransportIndication,
        ], true);

        return [
            $this->distributionRow('stats.indication.transport.ground', $metrics->groundTransportIndication, $total, $hidden['ground_transport'] ?? null),
            $this->distributionRow('stats.indication.transport.air', $metrics->airTransportIndication, $total, $hidden['air_transport'] ?? null),
        ];
    }

    /**
     * @return list<IndicationDistributionRow>
     */
    public function buildResourcesDistribution(IndicationDashboardMetricsRow $metrics, ?CellSuppressionContext $cells = null): array
    {
        $total = $metrics->totalIndication;
        $hidden = $this->hiddenCells($cells, ['resus' => $metrics->resusIndication, 'cathlab' => $metrics->cathlabIndication], false);

        return [
            $this->distributionRow('statistics.distribution.dim.requires_resus', $metrics->resusIndication, $total, $hidden['resus'] ?? null),
            $this->distributionRow('statistics.distribution.dim.requires_cathlab', $metrics->cathlabIndication, $total, $hidden['cathlab'] ?? null),
        ];
    }

    /**
     * @return list<IndicationDistributionRow>
     */
    public function buildClinicalFeatures(IndicationDashboardMetricsRow $metrics, ?CellSuppressionContext $cells = null): array
    {
        $total = $metrics->totalIndication;
        $features = [
            'with_physician' => ['statistics.distribution.dim.is_with_physician', $metrics->withPhysicianIndication],
            'cpr' => ['statistics.distribution.dim.is_cpr', $metrics->cprIndication],
            'ventilated' => ['statistics.distribution.dim.is_ventilated', $metrics->ventilatedIndication],
            'shock' => ['stats.analysis.feature.is_shock', $metrics->shockIndication],
            'pregnant' => ['stats.analysis.feature.is_pregnant', $metrics->pregnantIndication],
            'work_accident' => ['stats.analysis.feature.is_work_accident', $metrics->workAccidentIndication],
            'infectious' => ['field.infection', $metrics->infectiousIndication],
        ];
        $hidden = $this->hiddenCells($cells, array_map(static fn (array $feature): int => $feature[1], $features), false);

        $rows = [];
        foreach ($features as $key => [$label, $count]) {
            $rows[] = $this->distributionRow($label, $count, $total, $hidden[$key] ?? null);
        }

        return $rows;
    }

    /**
     * @param list<array{weekday:int,dayTimeBucketCode:int,count:int}> $cells
     */
    public function buildDayTimeHeatmap(array $cells, ?CellSuppressionContext $suppression = null): IndicationHeatmapData
    {
        return $this->buildWeekdayBucketHeatmap(
            $cells,
            'day_time',
            $suppression,
            'dayTimeBucketCode',
            array_map(
                static fn (AllocationStatsDayTimeBucketProjectionCode $case): int => $case->value,
                AllocationStatsDayTimeBucketProjectionCode::displayOrder(),
            ),
            static fn (int $code): string => AllocationStatsDayTimeBucketProjectionCode::from($code)->labelTranslationKey(),
        );
    }

    /**
     * @param list<array{weekday:int,shiftBucketCode:int,count:int}> $cells
     */
    public function buildShiftHeatmap(array $cells, ?CellSuppressionContext $suppression = null): IndicationHeatmapData
    {
        return $this->buildWeekdayBucketHeatmap(
            $cells,
            'shift',
            $suppression,
            'shiftBucketCode',
            array_map(
                static fn (AllocationStatsShiftBucketProjectionCode $case): int => $case->value,
                AllocationStatsShiftBucketProjectionCode::displayOrder(),
            ),
            static fn (int $code): string => AllocationStatsShiftBucketProjectionCode::from($code)->labelTranslationKey(),
        );
    }

    /**
     * @param list<array<string, int>> $cells
     * @param list<int>                $bucketCodes
     */
    private function buildWeekdayBucketHeatmap(
        array $cells,
        string $cellKeyPrefix,
        ?CellSuppressionContext $suppression,
        string $bucketField,
        array $bucketCodes,
        \Closure $labelTranslationKey,
    ): IndicationHeatmapData {
        $columnLabels = array_map(
            fn (int $code): string => $this->translator->trans($labelTranslationKey($code), [], 'statistics'),
            $bucketCodes,
        );

        $counts = [];
        foreach (self::ISO_WEEKDAYS as $weekday) {
            foreach ($bucketCodes as $bucketCode) {
                $count = 0;
                foreach ($cells as $cell) {
                    if ($cell['weekday'] === $weekday && $cell[$bucketField] === $bucketCode) {
                        $count = $cell['count'];
                        break;
                    }
                }
                $counts[sprintf('%s.%d.%d', $cellKeyPrefix, $weekday, $bucketCode)] = $count;
            }
        }
        // #1858: the cells of the matrix add up to the total, so they are one partition.
        $hidden = $this->hiddenCells($suppression, $counts, true);

        $matrix = [];
        $suppressedLabels = [];
        $rowLabels = [];
        $rowKeys = [];
        $max = 0;

        foreach (self::ISO_WEEKDAYS as $weekday) {
            $rowKeys[] = (string) $weekday;
            $rowLabels[] = $this->translator->trans('stats.indication.weekday.'.$weekday, [], 'statistics');
            $row = [];
            $labelRow = [];
            foreach ($bucketCodes as $bucketCode) {
                $key = sprintf('%s.%d.%d', $cellKeyPrefix, $weekday, $bucketCode);
                $reason = $hidden[$key] ?? null;
                $row[] = $reason instanceof CellSuppressionReason ? null : $counts[$key];
                $labelRow[] = $reason instanceof CellSuppressionReason ? $this->cellSuppressionLabel->label($reason) : null;
                if (!$reason instanceof CellSuppressionReason) {
                    $max = max($max, $counts[$key]);
                }
            }
            $matrix[] = $row;
            $suppressedLabels[] = $labelRow;
        }

        return new IndicationHeatmapData(
            $rowLabels,
            $columnLabels,
            $matrix,
            $max,
            $rowKeys,
            [] === $hidden ? [] : $suppressedLabels,
        );
    }

    private function distributionRow(string $labelTranslationKey, int $count, int $total, ?CellSuppressionReason $hidden = null): IndicationDistributionRow
    {
        if ($hidden instanceof CellSuppressionReason) {
            return new IndicationDistributionRow($labelTranslationKey, 0, 0.0, $this->cellSuppressionLabel->label($hidden));
        }

        return new IndicationDistributionRow(
            $labelTranslationKey,
            $count,
            $total > 0 ? round(100 * $count / $total, 1) : 0.0,
        );
    }

    private function segment(string $barClass, string $labelTranslationKey, int $count, int $total, ?CellSuppressionReason $hidden): IndicationSummarySegment
    {
        if ($hidden instanceof CellSuppressionReason) {
            return new IndicationSummarySegment($barClass, $labelTranslationKey, 0, 0.0, $this->cellSuppressionLabel->label($hidden));
        }

        return new IndicationSummarySegment(
            $barClass,
            $labelTranslationKey,
            $count,
            $total > 0 ? round(100 * $count / $total, 1) : 0.0,
        );
    }

    /**
     * Small cells hidden from a restricted viewer (#1858).
     *
     * @param array<string, int> $casesByKey
     * @param bool               $partition  whether the cells add up to a shown total (secondary suppression)
     *
     * @return array<string, CellSuppressionReason>
     */
    private function hiddenCells(?CellSuppressionContext $cells, array $casesByKey, bool $partition): array
    {
        if (!$cells instanceof CellSuppressionContext || !$cells->isActive()) {
            return [];
        }

        if ($partition) {
            return $cells->partition($casesByKey);
        }

        $hidden = [];
        foreach ($casesByKey as $key => $cases) {
            $reason = $cells->reason($key, $cases);
            if ($reason instanceof CellSuppressionReason) {
                $hidden[$key] = $reason;
            }
        }

        return $hidden;
    }
}
