<?php

declare(strict_types=1);

namespace App\Statistics\CaseFlow\Application\GeographicSegment;

use App\Allocation\Domain\Enum\AllocationUrgency;
use App\Statistics\Application\CellSuppression\CellSuppressionContext;
use App\Statistics\Application\CellSuppression\CellSuppressionLabel;
use App\Statistics\Application\CellSuppression\CellSuppressionReason;
use App\Statistics\Application\Mapping\AllocationStatsGenderProjectionCode;
use App\Statistics\Application\Mapping\AllocationStatsUrgencyProjectionCode;
use App\Statistics\Application\Mapping\ClinicalIndicatorDefinition;
use App\Statistics\Application\Mapping\ClinicalIndicatorDefinitions;
use App\Statistics\Application\Mapping\StatisticsAgeGroupBucketSql;
use App\Statistics\CaseFlow\Application\CaseFlowPrivacyPolicy;
use App\Statistics\CaseFlow\Application\DTO\CaseFlowCriteria;
use App\Statistics\CaseFlow\Infrastructure\Query\CaseFlowDispatchAreaMatch;
use App\Statistics\CaseFlow\Infrastructure\Query\GeographicSegmentDistributionQuery;
use App\Statistics\CaseFlow\Infrastructure\Query\GeographicSegmentMetricsQuery;

final readonly class GeographicSegmentProfileService
{
    public const string ENTIRE_AREA_LABEL = 'stats.case_flow.segment.entire_area';

    /** @var array<int, string> */
    private const array URGENCY_BAR_CLASSES = [
        1 => 'bg-red',
        2 => 'bg-yellow',
        3 => 'bg-green',
    ];

    /** @var array<int, string> */
    private const array GENDER_BAR_CLASSES = [
        1 => 'bg-primary',
        2 => 'bg-pink',
        3 => 'bg-purple',
    ];

    public function __construct(
        private GeographicSegmentMetricsQuery $metricsQuery,
        private GeographicSegmentDistributionQuery $distributionQuery,
        private CellSuppressionLabel $cellSuppressionLabel,
    ) {
    }

    /**
     * @param CellSuppressionContext $cells the viewer's small-cell rule (#2516); the hospitals behind the cells are
     *                                      read here, only for viewers it applies to
     */
    public function build(
        CaseFlowCriteria $criteria,
        GeographicSegmentCatalog $catalog,
        ?GeographicSegment $segment,
        GeographicSegmentProfileDimension $dimension,
        CellSuppressionContext $cells,
    ): GeographicSegmentProfileView {
        $dispatchAreaMatch = $criteria->isDispatchAreaScope()
            ? CaseFlowDispatchAreaMatch::Catchment
            : CaseFlowDispatchAreaMatch::Related;

        $metrics = $this->metricsQuery->fetch(
            $criteria->period->from,
            $criteria->period->toExclusive,
            $criteria->scope,
            $segment,
            $criteria->originStateId(),
            $criteria->drawerFilter,
            $dispatchAreaMatch,
        );

        $entireArea = !$segment instanceof GeographicSegment;
        $option = $segment instanceof GeographicSegment ? $catalog->find($segment) : null;
        if ($cells->isActive()) {
            $cells = $cells->with($this->distributionQuery->hospitalsByCell(
                $criteria->period->from,
                $criteria->period->toExclusive,
                $criteria->scope,
                $segment,
                $criteria->originStateId(),
                $criteria->drawerFilter,
                $dispatchAreaMatch,
                $dimension,
            ));
        }

        // The segment total is a cell too: below 10 cases for everybody, and the hospital rule for restricted viewers.
        $suppressed = $metrics->segmentCases < CaseFlowPrivacyPolicy::MIN_CASES_PER_CELL
            || $cells->reason('segment.total', $metrics->segmentCases) instanceof CellSuppressionReason;
        if (!$segment instanceof GeographicSegment) {
            $label = self::ENTIRE_AREA_LABEL;
            $translateLabel = true;
        } elseif ($option instanceof GeographicSegmentOption) {
            $label = $option->label;
            $translateLabel = $option->translateLabel;
        } else {
            $label = $segment->labelTranslationKey();
            $translateLabel = null !== $label;
        }
        $share = !$entireArea && $metrics->populationCases > 0
            ? round(100.0 * (float) $metrics->segmentCases / (float) $metrics->populationCases, 1)
            : null;
        $showMedianTransport = $entireArea || !$segment->isTravelTimeBand();
        // #2869: the median rests on the segment's cases with a valid transport time.
        $medianHidden = $cells->reason('segment.transport_valid', $metrics->segmentTransportValid);
        $medianTransport = $showMedianTransport && !$medianHidden instanceof CellSuppressionReason ? $metrics->medianTransportMinutes : null;

        if ($suppressed) {
            return new GeographicSegmentProfileView(
                $segment,
                $label,
                $translateLabel,
                true,
                true,
                $metrics->segmentCases,
                $metrics->populationCases,
                null,
                null,
                false,
                $dimension,
                [],
            );
        }

        $groups = $this->groupsForDimension(
            $criteria,
            $segment,
            $dimension,
            $dispatchAreaMatch,
            $metrics->segmentCases,
            $metrics->populationCases,
            !$entireArea,
            $cells,
        );

        return new GeographicSegmentProfileView(
            $segment,
            $label,
            $translateLabel,
            true,
            false,
            $metrics->segmentCases,
            $metrics->populationCases,
            $share,
            $medianTransport,
            $showMedianTransport,
            $dimension,
            $groups,
            $showMedianTransport && $medianHidden instanceof CellSuppressionReason ? $this->cellSuppressionLabel->observationsLabel($medianHidden) : null,
            null === $medianTransport ? null : $metrics->segmentTransportValid,
        );
    }

    /**
     * @return list<GeographicSegmentDistributionGroup>
     */
    private function groupsForDimension(
        CaseFlowCriteria $criteria,
        ?GeographicSegment $segment,
        GeographicSegmentProfileDimension $dimension,
        CaseFlowDispatchAreaMatch $dispatchAreaMatch,
        int $segmentCases,
        int $populationCases,
        bool $compareToReference,
        CellSuppressionContext $cells,
    ): array {
        $from = $criteria->period->from;
        $toExclusive = $criteria->period->toExclusive;
        $scope = $criteria->scope;
        $originStateId = $criteria->originStateId();
        $drawerFilter = $criteria->drawerFilter;

        return match ($dimension) {
            GeographicSegmentProfileDimension::Overview => [
                new GeographicSegmentDistributionGroup(
                    'stats.case_flow.segment.group.urgency',
                    $this->urgencyRows(
                        $this->distributionQuery->fetchUrgencyCounts(
                            $from,
                            $toExclusive,
                            $scope,
                            $segment,
                            $originStateId,
                            $drawerFilter,
                            $dispatchAreaMatch,
                        ),
                        $segmentCases,
                        $populationCases,
                        $compareToReference,
                        $cells,
                    ),
                ),
                new GeographicSegmentDistributionGroup(
                    'stats.case_flow.segment.group.gender',
                    $this->genderRows(
                        $this->distributionQuery->fetchGenderCounts(
                            $from,
                            $toExclusive,
                            $scope,
                            $segment,
                            $originStateId,
                            $drawerFilter,
                            $dispatchAreaMatch,
                        ),
                        $segmentCases,
                        $populationCases,
                        $compareToReference,
                        $cells,
                    ),
                ),
            ],
            GeographicSegmentProfileDimension::Age => [
                new GeographicSegmentDistributionGroup(
                    'stats.case_flow.segment.group.age',
                    $this->ageRows(
                        $this->distributionQuery->fetchAgeCounts(
                            $from,
                            $toExclusive,
                            $scope,
                            $segment,
                            $originStateId,
                            $drawerFilter,
                            $dispatchAreaMatch,
                        ),
                        $compareToReference,
                        $cells,
                    ),
                ),
            ],
            GeographicSegmentProfileDimension::Resources => [
                new GeographicSegmentDistributionGroup(
                    'stats.analysis.dimension.resources',
                    $this->indicatorRows(
                        $this->distributionQuery->fetchResourceCounts(
                            $from,
                            $toExclusive,
                            $scope,
                            $segment,
                            $originStateId,
                            $drawerFilter,
                            $dispatchAreaMatch,
                        ),
                        ClinicalIndicatorDefinitions::forDimension(ClinicalIndicatorDefinitions::DIMENSION_RESOURCES),
                        $segmentCases,
                        $populationCases,
                        $compareToReference,
                        $cells,
                    ),
                ),
            ],
            GeographicSegmentProfileDimension::Features => [
                new GeographicSegmentDistributionGroup(
                    'stats.analysis.dimension.features',
                    $this->indicatorRows(
                        $this->distributionQuery->fetchClinicalFeatureCounts(
                            $from,
                            $toExclusive,
                            $scope,
                            $segment,
                            $originStateId,
                            $drawerFilter,
                            $dispatchAreaMatch,
                        ),
                        ClinicalIndicatorDefinitions::forDimension(ClinicalIndicatorDefinitions::DIMENSION_FEATURES),
                        $segmentCases,
                        $populationCases,
                        $compareToReference,
                        $cells,
                    ),
                ),
            ],
        };
    }

    /**
     * @param array<int, GeographicSegmentCategoryCount> $counts
     *
     * @return list<GeographicSegmentDistributionRow>
     */
    private function urgencyRows(
        array $counts,
        int $segmentTotal,
        int $referenceTotal,
        bool $compareToReference,
        CellSuppressionContext $cells,
    ): array {
        $categories = [];
        foreach (AllocationStatsUrgencyProjectionCode::cases() as $code) {
            $categories['urgency.'.$code->value] = [
                AllocationUrgency::from($code->value)->label(),
                $counts[$code->value] ?? GeographicSegmentCategoryCount::empty(),
                self::URGENCY_BAR_CLASSES[$code->value] ?? 'bg-secondary',
            ];
        }

        return $this->rows($categories, true, $segmentTotal, $referenceTotal, $compareToReference, $cells);
    }

    /**
     * @param array<int, GeographicSegmentCategoryCount> $counts
     *
     * @return list<GeographicSegmentDistributionRow>
     */
    private function genderRows(
        array $counts,
        int $segmentTotal,
        int $referenceTotal,
        bool $compareToReference,
        CellSuppressionContext $cells,
    ): array {
        $categories = [];
        foreach (AllocationStatsGenderProjectionCode::cases() as $code) {
            $categories['gender.'.$code->value] = [
                $code->labelTranslationKey(),
                $counts[$code->value] ?? GeographicSegmentCategoryCount::empty(),
                self::GENDER_BAR_CLASSES[$code->value] ?? 'bg-secondary',
            ];
        }

        return $this->rows($categories, true, $segmentTotal, $referenceTotal, $compareToReference, $cells);
    }

    /**
     * @param array<string, GeographicSegmentCategoryCount> $counts
     *
     * @return list<GeographicSegmentDistributionRow>
     */
    private function ageRows(
        array $counts,
        bool $compareToReference,
        CellSuppressionContext $cells,
    ): array {
        // #1795: shares of the cases with an age; cases without one are left out of numerator and denominator.
        $segmentTotal = 0;
        $referenceTotal = 0;
        $categories = [];
        foreach (StatisticsAgeGroupBucketSql::DISPLAY_BUCKET_KEYS as $key) {
            $count = $counts[$key] ?? GeographicSegmentCategoryCount::empty();
            $segmentTotal += $count->segmentCount;
            $referenceTotal += $count->referenceCount;
            $categories['age.'.$key] = ['stats.benchmark.age_group.'.$key, $count, ''];
        }

        return $this->rows($categories, true, $segmentTotal, $referenceTotal, $compareToReference, $cells);
    }

    /**
     * @param array<string, GeographicSegmentCategoryCount> $counts
     * @param list<ClinicalIndicatorDefinition>             $definitions
     *
     * @return list<GeographicSegmentDistributionRow>
     */
    private function indicatorRows(
        array $counts,
        array $definitions,
        int $segmentTotal,
        int $referenceTotal,
        bool $compareToReference,
        CellSuppressionContext $cells,
    ): array {
        $categories = [];
        foreach ($definitions as $definition) {
            $categories[$definition->bucketKey] = [
                $definition->labelTranslationKey,
                $counts[$definition->bucketKey] ?? GeographicSegmentCategoryCount::empty(),
                '',
            ];
        }

        // A case can have several resources or features, so these rows do not add up to a total: single cells.
        return $this->rows($categories, false, $segmentTotal, $referenceTotal, $compareToReference, $cells);
    }

    /**
     * Applies the small-cell rule (#2516) to both sides of a table. A partition (urgency, gender, age groups) adds up
     * to the shown total and gets secondary suppression per side; overlapping rows are checked one by one.
     *
     * @param array<string, array{0: string, 1: GeographicSegmentCategoryCount, 2: string}> $categories cell key => [label key, counts, bar class]
     *
     * @return list<GeographicSegmentDistributionRow>
     */
    private function rows(
        array $categories,
        bool $partition,
        int $segmentTotal,
        int $referenceTotal,
        bool $compareToReference,
        CellSuppressionContext $cells,
    ): array {
        $hidden = [];
        foreach ($compareToReference ? ['segment', 'reference'] : ['segment'] as $side) {
            $cases = [];
            foreach ($categories as $key => [, $count]) {
                $cases[$side.'.'.$key] = 'segment' === $side ? $count->segmentCount : $count->referenceCount;
            }

            if ($partition) {
                $hidden += $cells->partition($cases);
                continue;
            }

            foreach ($cases as $key => $count) {
                $reason = $cells->reason($key, $count);
                if ($reason instanceof CellSuppressionReason) {
                    $hidden[$key] = $reason;
                }
            }
        }

        $rows = [];
        foreach ($categories as $key => [$labelKey, $count, $barClass]) {
            $rows[] = GeographicSegmentDistributionRow::fromCategory(
                $labelKey,
                $count,
                $segmentTotal,
                $referenceTotal,
                $compareToReference,
                $barClass,
                $this->label($hidden['segment.'.$key] ?? null),
                $this->label($hidden['reference.'.$key] ?? null),
            );
        }

        return $rows;
    }

    private function label(?CellSuppressionReason $reason): ?string
    {
        return $reason instanceof CellSuppressionReason ? $this->cellSuppressionLabel->label($reason) : null;
    }
}
