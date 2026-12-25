<?php

declare(strict_types=1);

namespace App\Statistics\AnalysisExplorer\Application;

use App\Statistics\AnalysisExplorer\Domain\AnalysisQuery;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisResultRow;
use App\Statistics\AnalysisExplorer\Domain\DTO\BoxPlotStats;
use App\Statistics\GenericAnalysis\Domain\DTO\AnalysisDimension;
use App\Statistics\GenericAnalysis\Domain\DTO\AnalysisQuery as GenericAnalysisQuery;
use App\Statistics\GenericAnalysis\Infrastructure\Query\GenericAnalysisRowValues;
use App\Statistics\GenericAnalysis\Registry\DimensionRegistry;
use App\Statistics\HospitalPopulation\Application\DescriptiveStatisticsCalculator;

final readonly class HospitalsDistributionResultMapper
{
    public function __construct(
        private DimensionRegistry $dimensionRegistry,
        private AnalysisDimensionLabelResolver $labelResolver,
        private DescriptiveStatisticsCalculator $descriptiveStatisticsCalculator,
        private ExplorerMetricProfileRegistry $profileRegistry,
    ) {
    }

    /**
     * @param list<array{bucket: mixed, series?: mixed, value: mixed}> $rawRows
     *
     * @return list<AnalysisResultRow>
     */
    public function map(array $rawRows, GenericAnalysisQuery $gaQuery, AnalysisQuery $query): array
    {
        $profile = $this->profileRegistry->profileFor($query->visualMetricKey);
        if (!$profile instanceof \App\Statistics\AnalysisExplorer\Domain\DTO\ExplorerMetricProfileDefinition) {
            return [];
        }

        $primary = $this->dimensionRegistry->get($gaQuery->primaryDimensionKey);
        $series = null !== $gaQuery->seriesDimensionKey
            ? $this->dimensionRegistry->get($gaQuery->seriesDimensionKey)
            : null;

        $this->labelResolver->warmDistributionEntityLabels($rawRows, $primary, $series);

        /** @var array<string, list<float>> $valuesByCell keyed by "bucket|series" */
        $valuesByCell = [];

        foreach ($rawRows as $rawRow) {
            // The same keys as in ExplorerCasesPerHospitalReaderInterface: the small-cell rule looks the cells up by key (#3286).
            $bucket = GenericAnalysisRowValues::bucket($rawRow['bucket'] ?? null);
            if (null === $bucket || '' === $bucket) {
                continue;
            }

            $bucketKey = (string) $bucket;
            $seriesValue = GenericAnalysisRowValues::bucket($rawRow['series'] ?? null);
            if ($series instanceof AnalysisDimension && (null === $seriesValue || '' === $seriesValue)) {
                continue;
            }

            $seriesKey = null !== $seriesValue && '' !== $seriesValue ? (string) $seriesValue : '';
            $value = $rawRow['value'] ?? null;
            if (!is_numeric($value)) {
                continue;
            }

            $valuesByCell[$bucketKey.'|'.$seriesKey][] = (float) $value;
        }

        $rows = [];
        foreach ($valuesByCell as $cellKey => $values) {
            $separatorPosition = strpos($cellKey, '|');
            $bucketKey = false === $separatorPosition ? $cellKey : substr($cellKey, 0, $separatorPosition);
            $seriesKey = false === $separatorPosition ? '' : substr($cellKey, $separatorPosition + 1);
            $stats = BoxPlotStats::fromDescriptiveStats(
                $this->descriptiveStatisticsCalculator->calculate($values),
            );

            $resolvedSeriesKey = '' === $seriesKey ? null : $seriesKey;

            $rows[] = new AnalysisResultRow(
                bucket: $bucketKey,
                bucketLabel: $this->labelResolver->labelFor($primary, $bucketKey),
                seriesKey: $resolvedSeriesKey,
                seriesLabel: $series instanceof AnalysisDimension && null !== $resolvedSeriesKey
                    ? $this->labelResolver->labelFor($series, $resolvedSeriesKey)
                    : null,
                metricValues: [
                    $query->visualMetricKey->value => $stats->median,
                ],
                boxPlot: $stats,
            );
        }

        // A dimension with a fixed display order (hospital size, a plugin dimension) keeps it; other buckets sort by key.
        $primaryOrder = $primary->bucketPositions();
        $seriesOrder = $series?->bucketPositions() ?? [];
        usort(
            $rows,
            static function (AnalysisResultRow $left, AnalysisResultRow $right) use ($primaryOrder, $seriesOrder): int {
                $bucketCompare = [$primaryOrder[$left->bucket] ?? 0, $left->bucket] <=> [$primaryOrder[$right->bucket] ?? 0, $right->bucket];
                if (0 !== $bucketCompare) {
                    return $bucketCompare;
                }

                $leftSeries = $left->seriesKey ?? '';
                $rightSeries = $right->seriesKey ?? '';

                return [$seriesOrder[$leftSeries] ?? 0, $leftSeries] <=> [$seriesOrder[$rightSeries] ?? 0, $rightSeries];
            },
        );

        return $rows;
    }
}
