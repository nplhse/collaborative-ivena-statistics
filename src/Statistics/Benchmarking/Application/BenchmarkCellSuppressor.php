<?php

declare(strict_types=1);

namespace App\Statistics\Benchmarking\Application;

use App\Statistics\Application\CellSuppression\CellSuppressionContext;
use App\Statistics\Application\CellSuppression\CellSuppressionLabel;
use App\Statistics\Application\CellSuppression\CellSuppressionReason;
use App\Statistics\Application\Mapping\AllocationStatsDayTimeBucketProjectionCode;
use App\Statistics\Application\Mapping\AllocationStatsShiftBucketProjectionCode;
use App\Statistics\Benchmarking\Application\DTO\BenchmarkDistribution;
use App\Statistics\Benchmarking\Application\DTO\BenchmarkDistributionBucket;
use App\Statistics\Benchmarking\Application\DTO\BenchmarkHeader;
use App\Statistics\Benchmarking\Application\DTO\BenchmarkHeatmapData;
use App\Statistics\Benchmarking\Application\DTO\BenchmarkInsight;
use App\Statistics\Benchmarking\Application\DTO\BenchmarkMetric;
use App\Statistics\Benchmarking\Application\DTO\BenchmarkMetricKey;
use App\Statistics\Benchmarking\Application\DTO\BenchmarkReport;
use App\Statistics\Benchmarking\Infrastructure\Query\Dto\BenchmarkAggregationResult;

/**
 * Applies the small-cell rule (#1858) to a finished comparison report, side by side: a hidden cell loses its count
 * and share and shows its text; ratios, deltas and insights that compare it are left out. Cells that add up to a
 * side's total (distributions, heatmaps) are partitions with secondary suppression.
 */
final readonly class BenchmarkCellSuppressor
{
    /** Report metric => count alias of the aggregation. */
    private const array METRIC_CELLS = [
        'total' => 'total',
        'with_physician' => 'with_physician',
        'resus' => 'resus',
        'cathlab' => 'cathlab',
        'cpr' => 'cpr',
        'ventilated' => 'ventilated',
        'shock' => 'shock',
        'infectious' => 'infectious',
        'urgency_emergency' => 'urgency_emergency',
        'age_80_plus' => 'age_80_plus',
        'night_daytime' => 'night_daytime',
        'weekend' => 'weekend',
    ];

    /** Partition distributions => row dimension of the aggregation. */
    private const array PARTITIONS = [
        'gender' => 'gender',
        'age_groups' => 'age_group',
        'transport_times' => 'transport_time',
        'transport_type' => 'transport_type',
        'day_time_buckets' => 'day_time_bucket',
        'shift_buckets' => 'shift_bucket',
        'urgency' => 'urgency',
    ];

    /** Insight id (without "_low") => count aliases it compares. */
    private const array INSIGHT_CELLS = [
        'physician' => ['with_physician'],
        'resus' => ['resus'],
        'cathlab' => ['cathlab'],
        'urgency_emergency' => ['urgency_emergency'],
        'age_80_plus' => ['age_80_plus'],
        'night_daytime' => ['night_daytime'],
        'weekend' => ['weekend'],
        'cpr' => ['cpr'],
        'ventilation' => ['ventilated'],
        'shock' => ['shock'],
        'infectious' => ['infectious'],
        'gender_balance' => ['male', 'female'],
        'age_old' => ['total', 'age_valid'],
        'age_young' => ['total', 'age_valid'],
        'transport_time_long' => ['total', 'transport_valid'],
        'transport_time_short' => ['total', 'transport_valid'],
    ];

    public function __construct(
        private CellSuppressionLabel $cellSuppressionLabel,
    ) {
    }

    /**
     * @param list<int>|null $ownHospitalIds null for viewers who see every cell
     */
    public function apply(BenchmarkReport $report, BenchmarkAggregationResult $aggregation, ?array $ownHospitalIds): BenchmarkReport
    {
        $contexts = $this->contexts($aggregation, $ownHospitalIds);
        if (null === $contexts) {
            return $report;
        }
        [$primary, $comparison] = $contexts;

        return new BenchmarkReport(
            $this->header($report->header, $primary, $comparison),
            array_values(array_filter(
                $report->insights,
                fn (BenchmarkInsight $insight): bool => $this->keepsInsight($insight->id, $aggregation, $primary, $comparison),
            )),
            $this->metrics($report->kpiMetrics, $primary, $comparison),
            $this->singleCells($report->indicationMix, 'indication.', $primary, $comparison),
            $this->dayTimeHeatmap($report->dayTimeCaseDistribution, $aggregation, $primary, $comparison),
            $this->shiftHeatmap($report->shiftCaseDistribution, $aggregation, $primary, $comparison),
            $this->partition($report->gender, $primary, $comparison),
            $this->partition($report->ageGroups, $primary, $comparison),
            $this->partition($report->transportTimes, $primary, $comparison),
            $this->partition($report->transportType, $primary, $comparison),
            $this->partition($report->dayTimeBuckets, $primary, $comparison),
            $this->partition($report->shiftBuckets, $primary, $comparison),
            $this->partition($report->urgency, $primary, $comparison),
            $this->singleCells($report->resourceProfile, '', $primary, $comparison),
            $this->singleCells($report->clinicalFeatures, '', $primary, $comparison),
            $report->hasInsufficientData,
            $report->suppressRatios,
        );
    }

    /**
     * The viewer's rule for each side, or null when the viewer sees every cell.
     *
     * @param list<int>|null $ownHospitalIds
     *
     * @return array{CellSuppressionContext, CellSuppressionContext}|null
     */
    public function contexts(BenchmarkAggregationResult $aggregation, ?array $ownHospitalIds): ?array
    {
        if (null === $ownHospitalIds) {
            return null;
        }

        return [
            new CellSuppressionContext($ownHospitalIds, $aggregation->primaryHospitalsByCell),
            new CellSuppressionContext($ownHospitalIds, $aggregation->comparisonHospitalsByCell),
        ];
    }

    public function totalLabel(CellSuppressionContext $side, int $total): ?string
    {
        return $this->label($side->reason('total', $total));
    }

    /**
     * @param list<BenchmarkMetric> $metrics
     *
     * @return list<BenchmarkMetric>
     */
    public function metrics(array $metrics, CellSuppressionContext $primary, CellSuppressionContext $comparison): array
    {
        // Means and medians follow the case count of their side, so read it before the total itself is hidden.
        [$primaryTotal, $comparisonTotal] = [0, 0];
        foreach ($metrics as $metric) {
            if (BenchmarkMetricKey::Total === $metric->key) {
                [$primaryTotal, $comparisonTotal] = [$metric->primaryNumerator, $metric->comparisonNumerator];
            }
        }

        return array_map(fn (BenchmarkMetric $metric): BenchmarkMetric => $this->metric($metric, $primary, $comparison, $primaryTotal, $comparisonTotal), $metrics);
    }

    public function dayTimeHeatmap(BenchmarkHeatmapData $heatmap, BenchmarkAggregationResult $aggregation, CellSuppressionContext $primary, CellSuppressionContext $comparison): BenchmarkHeatmapData
    {
        return $this->heatmap($heatmap, $aggregation, 'day_time_heatmap', array_map(
            static fn (AllocationStatsDayTimeBucketProjectionCode $code): int => $code->value,
            AllocationStatsDayTimeBucketProjectionCode::displayOrder(),
        ), $primary, $comparison);
    }

    public function shiftHeatmap(BenchmarkHeatmapData $heatmap, BenchmarkAggregationResult $aggregation, CellSuppressionContext $primary, CellSuppressionContext $comparison): BenchmarkHeatmapData
    {
        return $this->heatmap($heatmap, $aggregation, 'shift_heatmap', array_map(
            static fn (AllocationStatsShiftBucketProjectionCode $code): int => $code->value,
            AllocationStatsShiftBucketProjectionCode::displayOrder(),
        ), $primary, $comparison);
    }

    /**
     * Whether an insight (id with or without "_low" / "_neutral") compares only shown cells.
     */
    public function keepsInsight(string $insightId, BenchmarkAggregationResult $aggregation, CellSuppressionContext $primary, CellSuppressionContext $comparison): bool
    {
        $primaryCounts = $aggregation->primary->countsByAlias();
        $comparisonCounts = $aggregation->comparison->countsByAlias();

        return array_all(self::INSIGHT_CELLS[preg_replace('/_(low|neutral)$/', '', $insightId) ?? $insightId] ?? [], fn (string $cell): bool => !$primary->reason($cell, $primaryCounts[$cell] ?? 0) instanceof CellSuppressionReason && !$comparison->reason($cell, $comparisonCounts[$cell] ?? 0) instanceof CellSuppressionReason);
    }

    private function header(BenchmarkHeader $header, CellSuppressionContext $primary, CellSuppressionContext $comparison): BenchmarkHeader
    {
        return new BenchmarkHeader(
            $header->primaryScopeLabel,
            $header->comparisonScopeLabel,
            $header->primaryPeriodLabel,
            $header->comparisonPeriodLabel,
            $header->primaryTotal,
            $header->comparisonTotal,
            $this->totalLabel($primary, $header->primaryTotal),
            $this->totalLabel($comparison, $header->comparisonTotal),
        );
    }

    private function metric(BenchmarkMetric $metric, CellSuppressionContext $primary, CellSuppressionContext $comparison, int $primaryTotal, int $comparisonTotal): BenchmarkMetric
    {
        $valuesCell = $this->valuesCell($metric->key);
        if (null !== $valuesCell) {
            return $this->observationMetric($metric, $valuesCell, $primary, $comparison, $primaryTotal, $comparisonTotal);
        }

        $cell = self::METRIC_CELLS[$metric->key->value] ?? null;
        if (null === $cell) {
            return $metric;
        }

        $primaryLabel = $this->label($primary->reason($cell, $metric->primaryNumerator));
        $comparisonLabel = $this->label($comparison->reason($cell, $metric->comparisonNumerator));
        if (null === $primaryLabel && null === $comparisonLabel) {
            return $metric;
        }

        return new BenchmarkMetric(
            $metric->key,
            null === $primaryLabel ? $metric->primaryValue : 0.0,
            null === $comparisonLabel ? $metric->comparisonValue : 0.0,
            0.0,
            null,
            null,
            $metric->format,
            null === $primaryLabel ? $metric->primaryNumerator : 0,
            null === $primaryLabel ? $metric->primaryDenominator : 0,
            null === $comparisonLabel ? $metric->comparisonNumerator : 0,
            null === $comparisonLabel ? $metric->comparisonDenominator : 0,
            $primaryLabel,
            $comparisonLabel,
        );
    }

    /**
     * A mean or median of a side whose case count is hidden is hidden as well, with the total's text (#2790). It is
     * also hidden when its values or the hospitals of these values fail the rule, with the text for values (#2869).
     */
    private function observationMetric(BenchmarkMetric $metric, string $valuesCell, CellSuppressionContext $primary, CellSuppressionContext $comparison, int $primaryTotal, int $comparisonTotal): BenchmarkMetric
    {
        $primaryLabel = $this->label($primary->reason('total', $primaryTotal))
            ?? $this->observationsLabel($primary->reason($valuesCell, $metric->primaryObservations ?? 0));
        $comparisonLabel = $this->label($comparison->reason('total', $comparisonTotal))
            ?? $this->observationsLabel($comparison->reason($valuesCell, $metric->comparisonObservations ?? 0));
        if (null === $primaryLabel && null === $comparisonLabel) {
            return $metric;
        }

        return new BenchmarkMetric(
            $metric->key,
            null === $primaryLabel ? $metric->primaryValue : null,
            null === $comparisonLabel ? $metric->comparisonValue : null,
            null,
            null,
            null,
            $metric->format,
            primarySuppressionLabel: $primaryLabel,
            comparisonSuppressionLabel: $comparisonLabel,
            primaryObservations: null === $primaryLabel ? $metric->primaryObservations : null,
            comparisonObservations: null === $comparisonLabel ? $metric->comparisonObservations : null,
            primaryMissing: null === $primaryLabel && $metric->primaryMissing,
            comparisonMissing: null === $comparisonLabel && $metric->comparisonMissing,
        );
    }

    public function partition(BenchmarkDistribution $distribution, CellSuppressionContext $primary, CellSuppressionContext $comparison): BenchmarkDistribution
    {
        $prefix = (self::PARTITIONS[$distribution->dimension->value] ?? $distribution->dimension->value).'.';
        $primaryCases = [];
        $comparisonCases = [];
        foreach ($distribution->buckets as $bucket) {
            $primaryCases[$prefix.$bucket->key] = $bucket->primaryCount;
            $comparisonCases[$prefix.$bucket->key] = $bucket->comparisonCount;
        }

        return $this->withHidden($distribution, $prefix, $primary->partition($primaryCases), $comparison->partition($comparisonCases));
    }

    /**
     * Cells that do not add up to a shown total: overlapping features, or a list that is cut by thresholds.
     */
    public function singleCells(BenchmarkDistribution $distribution, string $prefix, CellSuppressionContext $primary, CellSuppressionContext $comparison): BenchmarkDistribution
    {
        $primaryHidden = [];
        $comparisonHidden = [];
        foreach ($distribution->buckets as $bucket) {
            $key = $prefix.$bucket->key;
            $primaryReason = $primary->reason($key, $bucket->primaryCount);
            $comparisonReason = $comparison->reason($key, $bucket->comparisonCount);
            if ($primaryReason instanceof CellSuppressionReason) {
                $primaryHidden[$key] = $primaryReason;
            }
            if ($comparisonReason instanceof CellSuppressionReason) {
                $comparisonHidden[$key] = $comparisonReason;
            }
        }

        return $this->withHidden($distribution, $prefix, $primaryHidden, $comparisonHidden);
    }

    /**
     * @param array<string, CellSuppressionReason> $primaryHidden
     * @param array<string, CellSuppressionReason> $comparisonHidden
     */
    private function withHidden(BenchmarkDistribution $distribution, string $prefix, array $primaryHidden, array $comparisonHidden): BenchmarkDistribution
    {
        if ([] === $primaryHidden && [] === $comparisonHidden) {
            return $distribution;
        }

        $buckets = [];
        foreach ($distribution->buckets as $bucket) {
            $primaryLabel = $this->label($primaryHidden[$prefix.$bucket->key] ?? null);
            $comparisonLabel = $this->label($comparisonHidden[$prefix.$bucket->key] ?? null);
            $buckets[] = null === $primaryLabel && null === $comparisonLabel ? $bucket : new BenchmarkDistributionBucket(
                $bucket->key,
                $bucket->label,
                null === $primaryLabel ? $bucket->primaryCount : 0,
                null === $comparisonLabel ? $bucket->comparisonCount : 0,
                null === $primaryLabel ? $bucket->primaryShare : 0.0,
                null === $comparisonLabel ? $bucket->comparisonShare : 0.0,
                null,
                $primaryLabel,
                $comparisonLabel,
            );
        }

        return new BenchmarkDistribution($distribution->dimension, $buckets);
    }

    /**
     * @param list<int> $bucketCodes matrix columns in display order
     */
    private function heatmap(
        BenchmarkHeatmapData $heatmap,
        BenchmarkAggregationResult $aggregation,
        string $dimension,
        array $bucketCodes,
        CellSuppressionContext $primary,
        CellSuppressionContext $comparison,
    ): BenchmarkHeatmapData {
        if ([] === $heatmap->deltaMatrix) {
            return $heatmap;
        }

        $primaryCases = [];
        $comparisonCases = [];
        foreach ($aggregation->distributionRows as $row) {
            if ($row->dimension === $dimension && null !== $row->bucketLabel) {
                $key = sprintf('%s.%s.%s', $dimension, $row->bucketKey, $row->bucketLabel);
                $primaryCases[$key] = $row->primaryCount;
                $comparisonCases[$key] = $row->comparisonCount;
            }
        }
        $primaryHidden = $primary->partition($primaryCases);
        $comparisonHidden = $comparison->partition($comparisonCases);
        if ([] === $primaryHidden && [] === $comparisonHidden) {
            return $heatmap;
        }

        $delta = [];
        $primaryShares = [];
        $comparisonShares = [];
        $primaryLabels = [];
        $comparisonLabels = [];
        $maxAbsDelta = 0.0;
        foreach ($heatmap->deltaMatrix as $rowIndex => $row) {
            $weekday = $rowIndex + 1;
            $deltaRow = [];
            $primaryRow = [];
            $comparisonRow = [];
            $primaryLabelRow = [];
            $comparisonLabelRow = [];
            foreach ($row as $columnIndex => $value) {
                $key = sprintf('%s.%d.%d', $dimension, $weekday, $bucketCodes[$columnIndex] ?? 0);
                $primaryLabel = $this->label($primaryHidden[$key] ?? null);
                $comparisonLabel = $this->label($comparisonHidden[$key] ?? null);
                $primaryLabelRow[] = $primaryLabel;
                $comparisonLabelRow[] = $comparisonLabel;
                $primaryRow[] = null === $primaryLabel ? ($heatmap->primaryShareMatrix[$rowIndex][$columnIndex] ?? null) : null;
                $comparisonRow[] = null === $comparisonLabel ? ($heatmap->comparisonShareMatrix[$rowIndex][$columnIndex] ?? null) : null;
                if (null !== $primaryLabel || null !== $comparisonLabel) {
                    $deltaRow[] = null;
                } else {
                    $deltaRow[] = $value;
                    $maxAbsDelta = max($maxAbsDelta, abs($value ?? 0.0));
                }
            }
            $delta[] = $deltaRow;
            $primaryShares[] = $primaryRow;
            $comparisonShares[] = $comparisonRow;
            $primaryLabels[] = $primaryLabelRow;
            $comparisonLabels[] = $comparisonLabelRow;
        }

        return new BenchmarkHeatmapData(
            $heatmap->rowLabels,
            $heatmap->columnLabels,
            $delta,
            $primaryShares,
            $comparisonShares,
            $maxAbsDelta,
            $primaryLabels,
            $comparisonLabels,
        );
    }

    private function label(?CellSuppressionReason $reason): ?string
    {
        return $reason instanceof CellSuppressionReason ? $this->cellSuppressionLabel->label($reason) : null;
    }

    /**
     * Means and medians => count alias of the values they rest on. They follow the side's total (#2790) and are judged
     * by their values and the hospitals of these values as well (#2869).
     */
    private function valuesCell(BenchmarkMetricKey $key): ?string
    {
        return match ($key) {
            BenchmarkMetricKey::MedianAge => 'age_valid',
            BenchmarkMetricKey::MedianTransport, BenchmarkMetricKey::MeanTransport => 'transport_valid',
            default => null,
        };
    }

    private function observationsLabel(?CellSuppressionReason $reason): ?string
    {
        return $reason instanceof CellSuppressionReason ? $this->cellSuppressionLabel->observationsLabel($reason) : null;
    }
}
