<?php

declare(strict_types=1);

namespace App\Statistics\Application\InsightCompare;

use App\Statistics\Benchmarking\Application\DTO\BenchmarkDistribution;
use App\Statistics\Benchmarking\Application\DTO\BenchmarkDistributionBucket;
use App\Statistics\Benchmarking\Application\DTO\BenchmarkMetricKey;
use App\Statistics\Benchmarking\Infrastructure\Query\Dto\BenchmarkAggregationResult;
use App\Statistics\Benchmarking\Infrastructure\Query\Dto\BenchmarkDistributionRow;
use App\Statistics\Benchmarking\Infrastructure\Query\Dto\BenchmarkSideCounts;
use App\Statistics\Infrastructure\Query\InsightCompare\Dto\InsightCompareAggregationResult;
use App\Statistics\Infrastructure\Query\InsightCompare\Dto\InsightCompareDistributionRow;
use App\Statistics\Infrastructure\Query\InsightCompare\Dto\InsightCompareSideCounts;

final readonly class InsightCompareBenchmarkAdapter
{
    public function toBenchmarkAggregation(InsightCompareAggregationResult $result): BenchmarkAggregationResult
    {
        $distributionRows = array_map(
            static fn (InsightCompareDistributionRow $row): BenchmarkDistributionRow => new BenchmarkDistributionRow(
                $row->dimension,
                $row->bucketKey,
                $row->bucketLabel,
                $row->sideACount,
                $row->sideBCount,
            ),
            $result->distributionRows,
        );

        return new BenchmarkAggregationResult(
            $this->toBenchmarkSideCounts($result->sideA),
            $this->toBenchmarkSideCounts($result->sideB),
            $distributionRows,
        );
    }

    public function buildUrgencyDistribution(
        InsightCompareSideCounts $sideA,
        InsightCompareSideCounts $sideB,
    ): BenchmarkDistribution {
        return $this->buildCountShareDistribution(
            BenchmarkMetricKey::Urgency,
            $sideA,
            $sideB,
            [
                ['1', 'stats.benchmark.urgency.emergency', $sideA->urgencyEmergency, $sideB->urgencyEmergency],
                ['2', 'stats.benchmark.urgency.inpatient', $sideA->urgencyInpatient, $sideB->urgencyInpatient],
                ['3', 'stats.benchmark.urgency.outpatient', $sideA->urgencyOutpatient, $sideB->urgencyOutpatient],
            ],
        );
    }

    /**
     * @param list<array{0: string, 1: string, 2: int, 3: int}> $items
     */
    private function buildCountShareDistribution(
        BenchmarkMetricKey $dimension,
        InsightCompareSideCounts $sideA,
        InsightCompareSideCounts $sideB,
        array $items,
    ): BenchmarkDistribution {
        $buckets = [];
        foreach ($items as [$key, $labelKey, $primaryNumerator, $comparisonNumerator]) {
            // #1788: a side without cases has no share.
            $primaryShare = $sideA->total > 0 ? $this->share($primaryNumerator, $sideA->total) : null;
            $comparisonShare = $sideB->total > 0 ? $this->share($comparisonNumerator, $sideB->total) : null;
            $buckets[] = new BenchmarkDistributionBucket(
                $key,
                $labelKey,
                $primaryNumerator,
                $comparisonNumerator,
                $primaryShare,
                $comparisonShare,
                null !== $primaryShare && null !== $comparisonShare && $comparisonShare > 0.0 ? $primaryShare / $comparisonShare : null,
            );
        }

        return new BenchmarkDistribution($dimension, $buckets);
    }

    private function share(int $numerator, int $total): float
    {
        if ($total <= 0) {
            return 0.0;
        }

        return ((float) $numerator / (float) $total) * 100.0;
    }

    private function toBenchmarkSideCounts(InsightCompareSideCounts $side): BenchmarkSideCounts
    {
        return new BenchmarkSideCounts(
            $side->total,
            $side->withPhysician,
            $side->resus,
            $side->cathlab,
            $side->cpr,
            $side->ventilated,
            $side->shock,
            $side->pregnant,
            $side->workAccident,
            $side->infectious,
            $side->urgencyEmergency,
            $side->urgencyInpatient,
            $side->urgencyOutpatient,
            $side->nightDaytime,
            $side->weekend,
            $side->age80Plus,
            $side->male,
            $side->female,
            $side->genderOther,
            $side->medianAge,
            null,
            $side->meanTransportMinutes,
            $side->ageValid,
            $side->transportValid,
        );
    }
}
