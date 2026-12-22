<?php

declare(strict_types=1);

namespace App\Statistics\ClosedDepartmentAssignments\Application;

use App\Allocation\Domain\Enum\AllocationGender;
use App\Statistics\Application\CellSuppression\CellSuppressionContext;
use App\Statistics\Application\CellSuppression\CellSuppressionLabel;
use App\Statistics\Application\CellSuppression\CellSuppressionReason;
use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Application\Mapping\StatisticsTransportTimeBucketSql;
use App\Statistics\Application\TimeSeries\TimeSeriesAxisFiller;
use App\Statistics\Application\TimeSeries\TimeSeriesDataLevel;
use App\Statistics\Application\TimeSeries\TimeSeriesDataLevelMap;
use App\Statistics\Application\TimeSeries\TimeSeriesGrain;
use App\Statistics\ClosedDepartmentAssignments\Application\DTO\ClosedDepartmentAssignmentsCriteria;
use App\Statistics\ClosedDepartmentAssignments\Application\DTO\ClosedDepartmentDistributionRow;
use App\Statistics\ClosedDepartmentAssignments\Application\DTO\ClosedDepartmentHeatmapData;
use App\Statistics\ClosedDepartmentAssignments\Application\DTO\ClosedDepartmentKpiSet;
use App\Statistics\ClosedDepartmentAssignments\Application\DTO\ClosedDepartmentNamedRow;
use App\Statistics\ClosedDepartmentAssignments\Application\DTO\ClosedDepartmentTimeSeries;
use App\Statistics\ClosedDepartmentAssignments\Application\DTO\ClosedDepartmentTransportStats;
use App\Statistics\ClosedDepartmentAssignments\Infrastructure\Query\Dto\ClosedDepartmentMetricsRow;
use App\Statistics\ClosedDepartmentAssignments\Infrastructure\Query\Dto\ClosedDepartmentSliceData;
use Psr\Clock\ClockInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class ClosedDepartmentAssignmentsAssembler
{
    /** @var list<int> */
    private const array ISO_WEEKDAYS = [1, 2, 3, 4, 5, 6, 7];

    private const int TWO_HOUR_SLOT_COUNT = 12;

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
        private ClosedDepartmentExploreUrlFactory $exploreUrlFactory,
        private ClockInterface $clock,
        private CellSuppressionLabel $cellSuppressionLabel,
    ) {
    }

    public function kpis(ClosedDepartmentMetricsRow $metrics, ?CellSuppressionContext $cells = null): ClosedDepartmentKpiSet
    {
        // #1858: a hidden count of closed-department assignments hides its share and its departments.
        $closedHidden = $this->label($cells?->reason('closed', $metrics->closedCount));
        if (null !== $closedHidden) {
            return new ClosedDepartmentKpiSet(
                0,
                $metrics->totalCount,
                null,
                0,
                $metrics->totalDepartmentCount,
                null,
                $closedHidden,
                $this->label($cells?->reason('total', $metrics->totalCount)),
            );
        }

        // #2869: the mean rests on the closed assignments with a valid transport time.
        $meanHidden = $cells?->reason('closed.transport_valid', $metrics->closedTransportValid);
        $mean = $meanHidden instanceof CellSuppressionReason ? null : $metrics->closedMeanTransportMinutes;

        return new ClosedDepartmentKpiSet(
            $metrics->closedCount,
            $metrics->totalCount,
            ClosedDepartmentShareMath::percent($metrics->closedCount, $metrics->totalCount),
            $metrics->closedDepartmentCount,
            $metrics->totalDepartmentCount,
            $mean,
            null,
            $this->label($cells?->reason('total', $metrics->totalCount)),
            $this->observationsLabel($meanHidden),
            null === $mean ? null : $metrics->closedTransportValid,
        );
    }

    public function timeSeries(
        ClosedDepartmentSliceData $slice,
        TimeSeriesGrain $grain,
        StatisticsPeriodBounds $period,
        ?\DateTimeImmutable $now = null,
        ?CellSuppressionContext $cells = null,
        ?TimeSeriesDataLevelMap $levels = null,
    ): ClosedDepartmentTimeSeries {
        $closedByKey = [];
        $totalByKey = [];
        foreach ($slice->timeSeriesRows as $row) {
            $key = TimeSeriesAxisFiller::isoKeyFromRow($row, $grain);
            $closedByKey[$key] = $row['closed'];
            $totalByKey[$key] = $row['total'];
        }

        $filledTotal = TimeSeriesAxisFiller::fill(
            $grain,
            $period,
            $totalByKey,
            $now ?? $this->clock->now(),
        );
        if ([] === $filledTotal) {
            return new ClosedDepartmentTimeSeries([], [], []);
        }

        // #1858: the closed counts of the points add up to the closed total, so they are one partition.
        // #2997: a point without data is a gap, not a zero, and not a cell.
        $pointLevels = [];
        foreach ($filledTotal as $point) {
            $pointLevels[$point['key']] = $levels?->level($point['key']) ?? TimeSeriesDataLevel::Complete;
        }

        $cases = [];
        foreach ($filledTotal as $point) {
            if (TimeSeriesDataLevel::Missing !== $pointLevels[$point['key']]) {
                $cases['time_series.'.$point['key']] = $closedByKey[$point['key']] ?? 0;
            }
        }
        $hidden = $cells?->partition($cases) ?? [];

        $labels = [];
        $counts = [];
        $shares = [];
        $suppressedLabels = [];
        foreach ($filledTotal as $point) {
            $labels[] = $point['key'];
            $closed = $closedByKey[$point['key']] ?? 0;
            $reason = $hidden['time_series.'.$point['key']] ?? null;
            $withheld = $reason instanceof CellSuppressionReason || TimeSeriesDataLevel::Missing === $pointLevels[$point['key']];
            $counts[] = $withheld ? null : $closed;
            $shares[] = $withheld ? null : ClosedDepartmentShareMath::percent($closed, $point['count']);
            $suppressedLabels[] = $this->label($reason);
        }

        return new ClosedDepartmentTimeSeries(
            $labels,
            $counts,
            $shares,
            [] === $hidden ? [] : $suppressedLabels,
            $levels instanceof TimeSeriesDataLevelMap ? array_values(array_map(static fn (TimeSeriesDataLevel $level): string => $level->value, $pointLevels)) : [],
        );
    }

    /**
     * @param list<array{id: ?int, name: string, closed: int, total: int}> $rows
     * @param array<string, scalar|null>                                   $exploreExtra
     *
     * @return list<ClosedDepartmentNamedRow>
     */
    public function namedRows(
        array $rows,
        int $closedTotal,
        ClosedDepartmentAssignmentsCriteria $criteria,
        string $idQueryKey,
        array $exploreExtra = [],
        ?CellSuppressionContext $cells = null,
        ?string $cellKind = null,
        bool $complete = false,
    ): array {
        $unknownLabel = $this->translator->trans('stats.closed_department.label.unknown', [], 'statistics');
        // #1858: a list that shows every value adds up to the closed total, so it gets a complement.
        $hidden = [];
        if ($cells instanceof CellSuppressionContext && null !== $cellKind) {
            $cases = [];
            foreach ($rows as $row) {
                $cases[$cellKind.'.'.($row['id'] ?? '')] = $row['closed'];
            }
            $hidden = $complete ? $cells->partition($cases) : [];
            if (!$complete) {
                foreach ($cases as $key => $closed) {
                    $reason = $cells->reason($key, $closed);
                    if ($reason instanceof CellSuppressionReason) {
                        $hidden[$key] = $reason;
                    }
                }
            }
        }
        $out = [];
        foreach ($rows as $row) {
            $name = '' !== $row['name'] ? $row['name'] : $unknownLabel;
            $extra = $exploreExtra;
            if (null !== $row['id']) {
                $extra[$idQueryKey] = $row['id'];
            } elseif ('occasion' === $idQueryKey) {
                $extra['occasion'] = 'none';
            }

            $reason = null !== $cellKind ? ($hidden[$cellKind.'.'.($row['id'] ?? '')] ?? null) : null;
            $out[] = $reason instanceof CellSuppressionReason
                ? new ClosedDepartmentNamedRow($row['id'], $name, 0, null, $this->exploreUrl($criteria, $extra), $this->label($reason))
                : new ClosedDepartmentNamedRow(
                    $row['id'],
                    $name,
                    $row['closed'],
                    ClosedDepartmentShareMath::percent($row['closed'], $closedTotal),
                    $this->exploreUrl($criteria, $extra),
                );
        }

        return $out;
    }

    /**
     * @return list<ClosedDepartmentDistributionRow>
     */
    public function gender(ClosedDepartmentMetricsRow $metrics, ?CellSuppressionContext $cells = null): array
    {
        // #1858: the gender rows of each side add up to that side, so each side is a partition.
        $closedHidden = $cells?->partition([
            'closed.gender.male' => $metrics->closedMale,
            'closed.gender.female' => $metrics->closedFemale,
            'closed.gender.other' => $metrics->closedOther,
        ]) ?? [];
        $regularHidden = $cells?->partition([
            'regular.gender.male' => $metrics->regularMale,
            'regular.gender.female' => $metrics->regularFemale,
            'regular.gender.other' => $metrics->regularOther,
        ]) ?? [];
        $keys = [
            AllocationGender::MALE->value => 'gender.male',
            AllocationGender::FEMALE->value => 'gender.female',
            AllocationGender::OTHER->value => 'gender.other',
        ];
        $counts = [
            AllocationGender::MALE->value => [$metrics->closedMale, $metrics->regularMale],
            AllocationGender::FEMALE->value => [$metrics->closedFemale, $metrics->regularFemale],
            AllocationGender::OTHER->value => [$metrics->closedOther, $metrics->regularOther],
        ];

        $rows = [];
        foreach (AllocationGender::cases() as $gender) {
            [$closedCount, $regularCount] = $counts[$gender->value];
            if (AllocationGender::OTHER === $gender && 0 === $closedCount && 0 === $regularCount) {
                continue;
            }

            $rows[] = $this->distributionRow(
                $gender->label(),
                $closedCount,
                $metrics->closedCount,
                $regularCount,
                $metrics->regularCount,
                null,
                self::GENDER_BAR_CLASSES[$gender->value] ?? 'bg-secondary',
                null,
                $closedHidden['closed.'.$keys[$gender->value]] ?? null,
                $regularHidden['regular.'.$keys[$gender->value]] ?? null,
            );
        }

        return $rows;
    }

    /**
     * @return list<ClosedDepartmentDistributionRow>
     */
    public function urgency(
        ClosedDepartmentMetricsRow $metrics,
        ClosedDepartmentAssignmentsCriteria $criteria,
        ?CellSuppressionContext $cells = null,
    ): array {
        // #1858: the urgency rows of each side add up to that side, so each side is a partition.
        $closedHidden = $cells?->partition([
            'closed.urgency.1' => $metrics->closedSk1,
            'closed.urgency.2' => $metrics->closedSk2,
            'closed.urgency.3' => $metrics->closedSk3,
        ]) ?? [];
        $regularHidden = $cells?->partition([
            'regular.urgency.1' => $metrics->regularSk1,
            'regular.urgency.2' => $metrics->regularSk2,
            'regular.urgency.3' => $metrics->regularSk3,
        ]) ?? [];

        return [
            $this->distributionRow(
                'stats.closed_department.urgency.sk1',
                $metrics->closedSk1,
                $metrics->closedCount,
                $metrics->regularSk1,
                $metrics->regularCount,
                $criteria,
                self::URGENCY_BAR_CLASSES[1],
                ['urgency' => '1'],
                $closedHidden['closed.urgency.1'] ?? null,
                $regularHidden['regular.urgency.1'] ?? null,
            ),
            $this->distributionRow(
                'stats.closed_department.urgency.sk2',
                $metrics->closedSk2,
                $metrics->closedCount,
                $metrics->regularSk2,
                $metrics->regularCount,
                $criteria,
                self::URGENCY_BAR_CLASSES[2],
                ['urgency' => '2'],
                $closedHidden['closed.urgency.2'] ?? null,
                $regularHidden['regular.urgency.2'] ?? null,
            ),
            $this->distributionRow(
                'stats.closed_department.urgency.sk3',
                $metrics->closedSk3,
                $metrics->closedCount,
                $metrics->regularSk3,
                $metrics->regularCount,
                $criteria,
                self::URGENCY_BAR_CLASSES[3],
                ['urgency' => '3'],
                $closedHidden['closed.urgency.3'] ?? null,
                $regularHidden['regular.urgency.3'] ?? null,
            ),
        ];
    }

    /**
     * @return list<ClosedDepartmentDistributionRow>
     */
    public function resources(
        ClosedDepartmentMetricsRow $metrics,
        ClosedDepartmentAssignmentsCriteria $criteria,
        ?CellSuppressionContext $cells = null,
    ): array {
        return [
            $this->distributionRow(
                'statistics.distribution.dim.requires_resus',
                $metrics->closedResus,
                $metrics->closedCount,
                $metrics->regularResus,
                $metrics->regularCount,
                $criteria,
                extra: ['requiresResus' => 1],
                closedHidden: $cells?->reason('closed.resus', $metrics->closedResus),
                regularHidden: $cells?->reason('regular.resus', $metrics->regularResus),
            ),
            $this->distributionRow(
                'statistics.distribution.dim.requires_cathlab',
                $metrics->closedCathlab,
                $metrics->closedCount,
                $metrics->regularCathlab,
                $metrics->regularCount,
                $criteria,
                extra: ['requiresCathlab' => 1],
                closedHidden: $cells?->reason('closed.cathlab', $metrics->closedCathlab),
                regularHidden: $cells?->reason('regular.cathlab', $metrics->regularCathlab),
            ),
        ];
    }

    /**
     * @return list<ClosedDepartmentDistributionRow>
     */
    public function clinicalFeatures(
        ClosedDepartmentMetricsRow $metrics,
        ClosedDepartmentAssignmentsCriteria $criteria,
        ?CellSuppressionContext $cells = null,
    ): array {
        return [
            $this->distributionRow(
                'statistics.distribution.dim.is_with_physician',
                $metrics->closedWithPhysician,
                $metrics->closedCount,
                $metrics->regularWithPhysician,
                $metrics->regularCount,
                $criteria,
                extra: [],
                closedHidden: $cells?->reason('closed.with_physician', $metrics->closedWithPhysician),
                regularHidden: $cells?->reason('regular.with_physician', $metrics->regularWithPhysician),
            ),
            $this->distributionRow(
                'statistics.distribution.dim.is_cpr',
                $metrics->closedCpr,
                $metrics->closedCount,
                $metrics->regularCpr,
                $metrics->regularCount,
                $criteria,
                extra: ['isCPR' => 1],
                closedHidden: $cells?->reason('closed.cpr', $metrics->closedCpr),
                regularHidden: $cells?->reason('regular.cpr', $metrics->regularCpr),
            ),
            $this->distributionRow(
                'statistics.distribution.dim.is_ventilated',
                $metrics->closedVentilated,
                $metrics->closedCount,
                $metrics->regularVentilated,
                $metrics->regularCount,
                $criteria,
                extra: ['isVentilated' => 1],
                closedHidden: $cells?->reason('closed.ventilated', $metrics->closedVentilated),
                regularHidden: $cells?->reason('regular.ventilated', $metrics->regularVentilated),
            ),
            $this->distributionRow(
                'stats.analysis.feature.is_shock',
                $metrics->closedShock,
                $metrics->closedCount,
                $metrics->regularShock,
                $metrics->regularCount,
                $criteria,
                extra: ['isShock' => 1],
                closedHidden: $cells?->reason('closed.shock', $metrics->closedShock),
                regularHidden: $cells?->reason('regular.shock', $metrics->regularShock),
            ),
            $this->distributionRow(
                'stats.analysis.feature.is_pregnant',
                $metrics->closedPregnant,
                $metrics->closedCount,
                $metrics->regularPregnant,
                $metrics->regularCount,
                $criteria,
                extra: ['isPregnant' => 1],
                closedHidden: $cells?->reason('closed.pregnant', $metrics->closedPregnant),
                regularHidden: $cells?->reason('regular.pregnant', $metrics->regularPregnant),
            ),
        ];
    }

    public function transport(
        ClosedDepartmentMetricsRow $metrics,
        ClosedDepartmentSliceData $slice,
        ?CellSuppressionContext $cells = null,
    ): ClosedDepartmentTransportStats {
        $keys = StatisticsTransportTimeBucketSql::DISPLAY_BUCKET_KEYS;
        if (($slice->closedTransportBuckets['unknown'] ?? 0) + ($slice->regularTransportBuckets['unknown'] ?? 0) > 0) {
            $keys[] = 'unknown';
        }
        // #2966: the buckets of the closed and of all assignments each add up to their side, so each is a partition.
        $closedBucketHidden = $this->bucketsHidden($cells, 'closed', $metrics->closedCount, $keys, $slice->closedTransportBuckets, []);
        $allBucketHidden = $this->bucketsHidden($cells, 'all', $metrics->totalCount, $keys, $slice->closedTransportBuckets, $slice->regularTransportBuckets);
        [$closedBuckets, $regularBuckets, $totalBuckets] = $this->alignedTransportBuckets(
            $keys,
            $slice->closedTransportBuckets,
            $slice->regularTransportBuckets,
            $metrics->closedCount,
            $metrics->regularCount,
            $metrics->totalCount,
            $closedBucketHidden,
            $allBucketHidden,
        );

        // #2869: each mean must pass on its side's count and on its values; the difference needs both means.
        $closedHidden = $cells?->reason('closed', $metrics->closedCount)
            ?? $cells?->reason('closed.transport_valid', $metrics->closedTransportValid);
        $regularHidden = $cells?->reason('regular', $metrics->regularCount)
            ?? $cells?->reason('regular.transport_valid', $metrics->regularTransportValid);
        $closedMean = $closedHidden instanceof CellSuppressionReason ? null : $metrics->closedMeanTransportMinutes;
        $regularMean = $regularHidden instanceof CellSuppressionReason ? null : $metrics->regularMeanTransportMinutes;

        return new ClosedDepartmentTransportStats(
            $this->roundMinutes($closedMean),
            $this->roundMinutes($regularMean),
            ClosedDepartmentShareMath::deltaMinutes($closedMean, $regularMean),
            $closedBuckets,
            $regularBuckets,
            $totalBuckets,
            $this->transportHiddenLabel($cells, 'closed', $metrics->closedCount, $closedHidden),
            $this->transportHiddenLabel($cells, 'regular', $metrics->regularCount, $regularHidden),
            null === $closedMean ? null : $metrics->closedTransportValid,
            null === $regularMean ? null : $metrics->regularTransportValid,
        );
    }

    /**
     * Texts of the hidden transport-time buckets of one side, keyed by bucket. A hidden side count hides every bucket.
     *
     * @param list<string>       $keys
     * @param array<string, int> $counts
     * @param array<string, int> $moreCounts added to $counts (all assignments: closed and regular)
     *
     * @return array<string, string>
     */
    private function bucketsHidden(?CellSuppressionContext $cells, string $side, int $sideCount, array $keys, array $counts, array $moreCounts): array
    {
        if (!$cells instanceof CellSuppressionContext) {
            return [];
        }

        $sideHidden = $this->label($cells->reason('closed' === $side ? 'closed' : 'total', $sideCount));
        if (null !== $sideHidden) {
            return array_fill_keys($keys, $sideHidden);
        }

        $cases = [];
        foreach ($keys as $key) {
            $cases[$side.'.transport.'.$key] = ($counts[$key] ?? 0) + ($moreCounts[$key] ?? 0);
        }

        $hidden = [];
        foreach ($cells->partition($cases) as $cellKey => $reason) {
            $hidden[substr($cellKey, \strlen($side.'.transport.'))] = (string) $this->label($reason);
        }

        return $hidden;
    }

    private function observationsLabel(?CellSuppressionReason $reason): ?string
    {
        return $reason instanceof CellSuppressionReason ? $this->cellSuppressionLabel->observationsLabel($reason) : null;
    }

    /**
     * A hidden side count keeps its own text (#1858); a mean hidden only for its values gets the values text.
     */
    private function transportHiddenLabel(?CellSuppressionContext $cells, string $side, int $count, ?CellSuppressionReason $hidden): ?string
    {
        if (!$hidden instanceof CellSuppressionReason) {
            return null;
        }

        $countHidden = $cells?->reason($side, $count);

        return $countHidden instanceof CellSuppressionReason ? $this->label($countHidden) : $this->observationsLabel($hidden);
    }

    public function weekdayDayTimeHeatmap(ClosedDepartmentSliceData $slice, ?CellSuppressionContext $cells = null): ClosedDepartmentHeatmapData
    {
        $counts = [];
        foreach ($slice->weekdayDayTimeCells as $cell) {
            $counts[$cell['weekday']][$cell['twoHourSlot']] = $cell['count'];
        }
        // #1858: the cells add up to the closed total, so they are one partition.
        $cases = [];
        foreach (self::ISO_WEEKDAYS as $weekday) {
            for ($slot = 0; $slot < self::TWO_HOUR_SLOT_COUNT; ++$slot) {
                $cases[sprintf('weekday_day_time.%d.%d', $weekday, $slot)] = $counts[$weekday][$slot] ?? 0;
            }
        }
        $hidden = $cells?->partition($cases) ?? [];
        $suppressedLabels = [];

        $columnLabels = [];
        for ($slot = 0; $slot < self::TWO_HOUR_SLOT_COUNT; ++$slot) {
            $columnLabels[] = sprintf('%02d–%02d', $slot * 2, ($slot + 1) * 2);
        }

        $matrix = [];
        $rowLabels = [];
        $max = 0;
        foreach (self::ISO_WEEKDAYS as $weekday) {
            $rowLabels[] = $this->translator->trans('stats.indication.weekday.'.$weekday, [], 'statistics');
            $row = [];
            $labelRow = [];
            for ($slot = 0; $slot < self::TWO_HOUR_SLOT_COUNT; ++$slot) {
                $count = $counts[$weekday][$slot] ?? 0;
                $reason = $hidden[sprintf('weekday_day_time.%d.%d', $weekday, $slot)] ?? null;
                $row[] = $reason instanceof CellSuppressionReason ? null : $count;
                $labelRow[] = $this->label($reason);
                if (!$reason instanceof CellSuppressionReason) {
                    $max = max($max, $count);
                }
            }
            $matrix[] = $row;
            $suppressedLabels[] = $labelRow;
        }

        return new ClosedDepartmentHeatmapData($rowLabels, $columnLabels, $matrix, $max, [] === $hidden ? [] : $suppressedLabels);
    }

    /**
     * @param array<string, scalar|null> $extra
     */
    public function exploreUrl(ClosedDepartmentAssignmentsCriteria $criteria, array $extra = []): ?string
    {
        if (!$criteria->canExplore) {
            return null;
        }

        return $this->exploreUrlFactory->listUrl($criteria->filter, $criteria->period, $extra);
    }

    /**
     * @param list<string>          $keys
     * @param array<string, int>    $closedCounts
     * @param array<string, int>    $regularCounts
     * @param array<string, string> $closedHidden  texts of hidden closed buckets (#2966)
     * @param array<string, string> $allHidden     texts of hidden buckets of all assignments (#2966)
     *
     * @return array{0: list<ClosedDepartmentDistributionRow>, 1: list<ClosedDepartmentDistributionRow>, 2: list<ClosedDepartmentDistributionRow>}
     */
    private function alignedTransportBuckets(
        array $keys,
        array $closedCounts,
        array $regularCounts,
        int $closedTotal,
        int $regularTotal,
        int $allTotal,
        array $closedHidden = [],
        array $allHidden = [],
    ): array {
        $closedRows = [];
        $regularRows = [];
        $totalRows = [];
        foreach ($keys as $key) {
            $closedCount = $closedCounts[$key] ?? 0;
            $regularCount = $regularCounts[$key] ?? 0;
            $label = StatisticsTransportTimeBucketSql::translationKey($key);
            $closedRows[] = isset($closedHidden[$key])
                ? new ClosedDepartmentDistributionRow($label, 0, null, suppressionLabel: $closedHidden[$key])
                : new ClosedDepartmentDistributionRow(
                    $label,
                    $closedCount,
                    ClosedDepartmentShareMath::percent($closedCount, $closedTotal),
                );
            $regularRows[] = new ClosedDepartmentDistributionRow(
                $label,
                $regularCount,
                ClosedDepartmentShareMath::percent($regularCount, $regularTotal),
            );
            $totalRows[] = isset($allHidden[$key])
                ? new ClosedDepartmentDistributionRow($label, 0, null, suppressionLabel: $allHidden[$key])
                : new ClosedDepartmentDistributionRow(
                    $label,
                    $closedCount + $regularCount,
                    ClosedDepartmentShareMath::percent($closedCount + $regularCount, $allTotal),
                );
        }

        return [$closedRows, $regularRows, $totalRows];
    }

    /**
     * @param array<string, scalar|null>|null $extra
     */
    private function distributionRow(
        string $key,
        int $closedCount,
        int $closedTotal,
        int $regularCount,
        int $regularTotal,
        ?ClosedDepartmentAssignmentsCriteria $criteria,
        string $barClass = 'bg-primary',
        ?array $extra = null,
        ?CellSuppressionReason $closedHidden = null,
        ?CellSuppressionReason $regularHidden = null,
    ): ClosedDepartmentDistributionRow {
        $closedPercent = $closedHidden instanceof CellSuppressionReason ? null : ClosedDepartmentShareMath::percent($closedCount, $closedTotal);
        $regularPercent = $regularHidden instanceof CellSuppressionReason ? null : ClosedDepartmentShareMath::percent($regularCount, $regularTotal);
        $exploreUrl = null;
        if ($criteria instanceof ClosedDepartmentAssignmentsCriteria && null !== $extra) {
            $exploreUrl = [] === $extra
                ? $this->exploreUrl($criteria)
                : $this->exploreUrl($criteria, $extra);
        }

        return new ClosedDepartmentDistributionRow(
            $key,
            $closedHidden instanceof CellSuppressionReason ? 0 : $closedCount,
            $closedPercent ?? 0.0,
            $exploreUrl,
            $barClass,
            $regularPercent,
            ClosedDepartmentShareMath::deltaPp($closedPercent, $regularPercent),
            $this->label($closedHidden),
        );
    }

    private function label(?CellSuppressionReason $reason): ?string
    {
        return $reason instanceof CellSuppressionReason ? $this->cellSuppressionLabel->label($reason) : null;
    }

    private function roundMinutes(?float $value): ?float
    {
        if (null === $value) {
            return null;
        }

        return round($value, 1);
    }
}
