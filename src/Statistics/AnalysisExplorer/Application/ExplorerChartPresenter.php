<?php

declare(strict_types=1);

namespace App\Statistics\AnalysisExplorer\Application;

use App\Allocation\Domain\Enum\AllocationUrgency;
use App\Statistics\AnalysisExplorer\Application\DTO\AnalysisMatrix;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisAxisRef;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisRunResult;
use App\Statistics\AnalysisExplorer\Domain\DTO\BoxPlotStats;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDimensionKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisMetricKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\BoxPlotTableColumn;
use App\Statistics\AnalysisExplorer\Domain\Enum\ChartPresentationType;
use App\Statistics\AnalysisExplorer\Domain\PresentationConfig;
use App\Statistics\Application\CellSuppression\HiddenChartValues;
use App\Statistics\Application\Mapping\AllocationStatsGenderProjectionCode;
use App\Statistics\Application\TimeSeries\TimeSeriesDataLevel;
use App\Statistics\GenericAnalysis\Application\ChartPrimaryBucketLimiter;
use App\Statistics\GenericAnalysis\Registry\MetricRegistry;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class ExplorerChartPresenter
{
    public function __construct(
        private ExplorerDimensionLabel $dimensionLabels,
        private ExplorerMetricLabel $metricLabels,
        private ExplorerMetricKeyMapper $metricKeyMapper,
        private MetricRegistry $metricRegistry,
        private ChartPrimaryBucketLimiter $primaryBucketLimiter,
        private TranslatorInterface $translator,
        private ExplorerMetricProfileRegistry $profileRegistry,
    ) {
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function buildSpecs(AnalysisRunResult $result, PresentationConfig $presentation, bool $plotSeriesShare = false): array
    {
        if ([] === $result->rows) {
            return [];
        }

        // With the reference comparison and "show percent" (#1346) the chart plots the share within each group:
        // a single hospital and the pooled rest only compare as shares, not as absolute counts.
        if ($plotSeriesShare) {
            $result = new AnalysisRunResult(
                title: $result->title,
                metricKeys: $result->metricKeys,
                visualMetricKey: AnalysisMetricKey::PercentOfSeries,
                rowAxis: $result->rowAxis,
                columnAxis: $result->columnAxis,
                rows: $result->rows,
                totals: $result->totals,
                suppressedLabels: $result->suppressedLabels,
                measureKey: $result->measureKey,
                columnKeys: $result->columnKeys,
                dataLevels: $result->dataLevels,
                seasonalYears: $result->seasonalYears,
            );
        }

        $spec = $result->hasSeries()
            ? match ($presentation->chartType) {
                ChartPresentationType::BoxPlot => $this->buildMultiSeriesBoxPlotSpec($result, $presentation),
                ChartPresentationType::Heatmap => $this->buildHeatmapSpec($result, $presentation),
                default => $this->buildMultiSeriesSpec($result, $presentation),
            }
        : $this->buildSingleSeriesSpec($result, $presentation);

        // Shares within each group add up per group, not per bucket: bars are grouped, never stacked.
        if ($plotSeriesShare && $result->hasSeries()) {
            unset($spec['stacked']);
            $spec['barGrouped'] = true;
            $spec['seriesShare'] = true;
        }

        $spec = $this->withAbsentLabels($result->hasSuppressedCells() ? $this->withSuppressedCells($spec, $result) : $spec, $result);
        $spec = $this->withIncompletePeriods($this->withColorKeys($spec, $result), $result);
        $spec = $this->withTooltipLabels($spec, $result);
        if ($this->allValuesHidden($spec, $result)) {
            $spec['allHidden'] = true;
        }

        return [$presentation->chartType->value => $spec];
    }

    /**
     * Whether the chart draws nothing because of hidden values (#2996). A box plot has no gaps for hidden cells, so it
     * is hidden when no box is left and at least one cell is hidden.
     *
     * @param array<string, mixed> $spec
     */
    private function allValuesHidden(array $spec, AnalysisRunResult $result): bool
    {
        if (!$result->hasSuppressedCells()) {
            return false;
        }

        if ('boxPlot' === $spec['chartType']) {
            return [] === array_merge(...array_column($spec['series'], 'data'))
                && array_any($result->rows, static fn (\App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisResultRow $row): bool => null !== $result->suppressedLabel($row->bucket, $row->seriesKey, $result->visualMetricKey));
        }

        return isset($spec['series'])
            ? HiddenChartValues::areAll(array_column($spec['series'], 'data'), array_column($spec['series'], 'suppressedLabels'))
            : HiddenChartValues::areAll($spec['matrix'] ?? $spec['values'], $spec['suppressedLabels']);
    }

    /**
     * Hidden cells (#1859) are gaps (null) with their text in a parallel `suppressedLabels` list: per chart for one
     * series, per series for several, per cell for the heatmap. Box plots already leave hidden cells out. Points are
     * found by their labels, which are unique per axis, so the row limit needs no special handling.
     *
     * @param array<string, mixed> $spec
     *
     * @return array<string, mixed>
     */
    private function withSuppressedCells(array $spec, AnalysisRunResult $result): array
    {
        $bucketByLabel = [];
        $seriesByLabel = [];
        foreach ($result->rows as $row) {
            $bucketByLabel[$row->bucketLabel] ??= $row->bucket;
            if (null !== $row->seriesKey) {
                $seriesByLabel[$row->seriesLabel ?? $row->seriesKey] ??= $row->seriesKey;
            }
        }
        $text = static fn (mixed $value): string => \is_scalar($value) ? (string) $value : '';
        $label = fn (string $bucketLabel, ?string $seriesLabel): ?string => isset($bucketByLabel[$bucketLabel])
            ? $result->suppressedLabel($bucketByLabel[$bucketLabel], null === $seriesLabel ? null : ($seriesByLabel[$seriesLabel] ?? $seriesLabel), $result->visualMetricKey)
            : null;

        if ('heatmap' === ($spec['chartType'] ?? null) && \is_array($spec['matrix'] ?? null)) {
            $suppressed = [];
            foreach (array_values($spec['rowLabels']) as $r => $rowLabel) {
                foreach (array_values($spec['columnLabels']) as $c => $columnLabel) {
                    $cellText = $label($text($rowLabel), $text($columnLabel));
                    $suppressed[$r][$c] = $cellText;
                    if (null !== $cellText) {
                        $spec['matrix'][$r][$c] = null;
                    }
                }
            }
            $spec['suppressedLabels'] = $suppressed;

            return $spec;
        }

        if (\in_array($spec['chartType'] ?? null, ['bar', 'line'], true) && \is_array($spec['labels'] ?? null)) {
            if (\is_array($spec['series'] ?? null)) {
                foreach ($spec['series'] as $j => $series) {
                    $texts = [];
                    foreach (array_values($spec['labels']) as $i => $bucketLabel) {
                        $texts[$i] = $label($text($bucketLabel), $text($series['name'] ?? ''));
                        if (null !== $texts[$i]) {
                            $spec['series'][$j]['data'][$i] = null;
                        }
                    }
                    $spec['series'][$j]['suppressedLabels'] = $texts;
                }

                return $spec;
            }

            $texts = [];
            foreach (array_values($spec['labels']) as $i => $bucketLabel) {
                $texts[$i] = $label($text($bucketLabel), null);
                if (null !== $texts[$i]) {
                    $spec['values'][$i] = null;
                    $spec['counts'][$i] = null;
                }
            }
            $spec['suppressedLabels'] = $texts;
        }

        return $spec;
    }

    /**
     * Values that do not exist (#2996) are gaps like the hidden ones, with the reason in a parallel `absentLabels` list.
     * It is a list of its own, so that a missing value is never taken for a hidden one.
     *
     * @param array<string, mixed> $spec
     *
     * @return array<string, mixed>
     */
    private function withAbsentLabels(array $spec, AnalysisRunResult $result): array
    {
        $matrix = AnalysisMatrix::fromRunResult($result);
        $rowKeys = array_flip(array_reverse($matrix->rowLabels, true));
        $columnKeys = array_flip(array_reverse($matrix->columnLabels, true));
        $text = function (mixed $value, ?string $suppressed, string $rowLabel, ?string $columnLabel) use ($matrix, $rowKeys, $columnKeys, $result): ?string {
            if (null !== $value || null !== $suppressed) {
                return null;
            }

            $state = $matrix->stateFor((string) $rowKeys[$rowLabel], null === $columnLabel ? '' : (string) ($columnKeys[$columnLabel] ?? ''), $result->visualMetricKey);

            return $this->translator->trans($state->labelTranslationKey(), [], 'statistics');
        };

        if ('heatmap' === $spec['chartType']) {
            foreach ($spec['matrix'] as $r => $values) {
                foreach ($values as $c => $value) {
                    $spec['absentLabels'][$r][$c] = $text($value, $spec['suppressedLabels'][$r][$c] ?? null, $spec['rowLabels'][$r], $spec['columnLabels'][$c]);
                }
            }

            return $spec;
        }

        if ('boxPlot' === $spec['chartType']) {
            return $spec;
        }

        if (isset($spec['series'])) {
            foreach ($spec['series'] as $j => $series) {
                foreach ($series['data'] as $i => $value) {
                    $spec['series'][$j]['absentLabels'][$i] = $text($value, $series['suppressedLabels'][$i] ?? null, $spec['labels'][$i], $series['name']);
                }
            }

            return $spec;
        }

        foreach ($spec['values'] as $i => $value) {
            $spec['absentLabels'][$i] = $text($value, $spec['suppressedLabels'][$i] ?? null, $spec['labels'][$i], null);
        }

        return $spec;
    }

    /**
     * Marks incomplete periods of a chronological axis (#2997): the chart marks these points and names the mark in the
     * tooltip. A heatmap has no markers, so its row labels carry the text.
     *
     * @param array<string, mixed> $spec
     *
     * @return array<string, mixed>
     */
    private function withIncompletePeriods(array $spec, AnalysisRunResult $result): array
    {
        if ($result->rowAxis->isTemporalPrimary() && $result->rowAxis->resolvedGrain()->isChronological()) {
            $spec['chronological'] = true;
        }

        $incomplete = [];
        foreach ($result->rows as $row) {
            if (TimeSeriesDataLevel::Partial === $result->dataLevel($row->bucket)) {
                $incomplete[$row->bucketLabel] = true;
            }
        }
        if ([] === $incomplete || 'boxPlot' === $spec['chartType']) {
            return $spec;
        }

        $text = $this->translator->trans('stats.time_series.incomplete', [], 'statistics');
        if ('heatmap' === $spec['chartType']) {
            $spec['rowLabels'] = array_map(static fn (string $label): string => isset($incomplete[$label]) ? $label.' ('.$text.')' : $label, $spec['rowLabels']);

            return $spec;
        }

        $spec['incomplete'] = array_map(static fn (string $label): bool => isset($incomplete[$label]), $spec['labels']);
        $spec['incompleteLabel'] = $text;

        return $spec;
    }

    /**
     * Names the category of each series, or of each row of a chart with one series, so that the chart uses the colours of
     * `domain-colours.css` (#2995). Only the urgency and the gender have colours; a heatmap colours the amount, not the category.
     *
     * @param array<string, mixed> $spec
     *
     * @return array<string, mixed>
     */
    private function withColorKeys(array $spec, AnalysisRunResult $result): array
    {
        $axis = $result->hasSeries() ? $result->columnAxis : $result->rowAxis;
        $categoryKey = match ($axis?->dimensionKey) {
            AnalysisDimensionKey::Urgency->value => static fn (string $code): string => 'urgency-'.$code,
            AnalysisDimensionKey::Gender->value => static fn (string $code): string => AllocationStatsGenderProjectionCode::tryFrom((int) $code)?->colorKey() ?? 'gender-unknown',
            default => null,
        };
        if ('heatmap' === $spec['chartType'] || null === $categoryKey) {
            return $spec;
        }

        $matrix = AnalysisMatrix::fromRunResult($result);
        $keys = array_flip($result->hasSeries() ? $matrix->columnLabels : $matrix->rowLabels);
        $colorKey = static fn (string $label): string => $categoryKey((string) ($keys[$label] ?? ''));

        if ($result->hasSeries()) {
            foreach ($spec['series'] as $j => $series) {
                $spec['series'][$j]['colorKey'] = $colorKey($series['name']);
            }

            return $spec;
        }

        $spec['colorKeys'] = array_map($colorKey, 'boxPlot' === $spec['chartType'] ? array_column($spec['series'][0]['data'], 'x') : $spec['labels']);

        return $spec;
    }

    /**
     * Gives the tooltip the code with the name of the urgency, "SK1 (Notfallversorgung)" (#3069). Axes and legend keep
     * the code.
     *
     * @param array<string, mixed> $spec
     *
     * @return array<string, mixed>
     */
    private function withTooltipLabels(array $spec, AnalysisRunResult $result): array
    {
        $matrix = AnalysisMatrix::fromRunResult($result);
        foreach ([[$result->rowAxis, $matrix->rowLabels], [$result->columnAxis, $matrix->columnLabels]] as [$axis, $labels]) {
            if (AnalysisDimensionKey::Urgency->value !== $axis?->dimensionKey) {
                continue;
            }
            foreach ($labels as $key => $label) {
                $urgency = AllocationUrgency::tryFrom((int) $key);
                if (null !== $urgency) {
                    $spec['tooltipLabels'][$label] = $this->translator->trans($urgency->label(), [], 'messages');
                }
            }
        }

        return $spec;
    }

    public function defaultChartType(PresentationConfig $presentation): string
    {
        return $presentation->chartType->value;
    }

    public function hasChart(AnalysisRunResult $result): bool
    {
        return [] !== $result->rows;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildSingleSeriesSpec(AnalysisRunResult $result, PresentationConfig $presentation): array
    {
        if (ChartPresentationType::BoxPlot === $presentation->chartType) {
            return $this->buildBoxPlotSpec($result, $presentation);
        }

        $labels = [];
        $values = [];

        foreach ($result->rows as $row) {
            $labels[] = $row->bucketLabel;
            $values[] = $row->visualValue($result->visualMetricKey);
        }

        [$labels, $values] = $this->applyRowLimit($labels, $values, [], $presentation, $result->rowAxis);

        return [
            'chartType' => match ($presentation->chartType) {
                ChartPresentationType::Line => 'line',
                default => 'bar',
            },
            'labels' => $labels,
            'values' => $values,
            'counts' => $values,
            'valueLabel' => $this->metricLabel($result->visualMetricKey, $result->measureKey),
            'valueFormat' => $this->metricFormat($result->visualMetricKey),
            'percentScale' => 'percent' === $this->metricFormat($result->visualMetricKey),
            'xAxisLabel' => $this->dimensionLabels->axisLabel($result->rowAxis, $result->seasonalYears),
            'yAxisLabel' => $this->metricLabel($result->visualMetricKey, $result->measureKey),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildBoxPlotSpec(AnalysisRunResult $result, PresentationConfig $presentation): array
    {
        $points = [];
        foreach ($result->rows as $row) {
            if (!$row->boxPlot instanceof BoxPlotStats) {
                continue;
            }

            $points[] = [
                'x' => $row->bucketLabel,
                'y' => $row->boxPlot->apexValues(),
            ];
        }

        $labels = array_map(static fn (array $point): string => $point['x'], $points);
        $cap = $presentation->chartRowLimit->cap();
        if (null !== $cap && \count($labels) > $cap && !$result->rowAxis->isTemporalPrimary()) {
            [$limitedLabels] = $this->primaryBucketLimiter->limit(
                $labels,
                array_map(static fn (array $point): float => $point['y'][2] ?? 0.0, $points),
                [],
                $cap,
                includeRemainderBucket: false,
            );
            $limitedLabelSet = array_flip($limitedLabels);
            $points = array_values(array_filter(
                $points,
                static fn (array $point): bool => isset($limitedLabelSet[$point['x']]),
            ));
        }

        return [
            'chartType' => 'boxPlot',
            'series' => [[
                'name' => $this->metricLabel($result->visualMetricKey, $result->measureKey),
                'type' => 'boxPlot',
                'data' => $points,
            ]],
            'boxLabels' => $this->boxLabels(),
            'xAxisLabel' => $this->dimensionLabels->axisLabel($result->rowAxis, $result->seasonalYears),
            'yAxisLabel' => $this->metricLabel($result->visualMetricKey, $result->measureKey),
            'valueFormat' => $this->metricFormat($result->visualMetricKey),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildMultiSeriesBoxPlotSpec(AnalysisRunResult $result, PresentationConfig $presentation): array
    {
        $matrix = AnalysisMatrix::fromRunResult($result);

        /** @var array<string, array<string, \App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisResultRow>> $rowsByCell */
        $rowsByCell = [];
        foreach ($result->rows as $row) {
            if (!$row->boxPlot instanceof BoxPlotStats) {
                continue;
            }

            $rowsByCell[$row->bucket][$row->seriesKey ?? ''] = $row;
        }

        $orderedRowKeys = $matrix->orderedRowKeys;
        $rowLabels = $matrix->chartLabels();
        $cap = $presentation->chartRowLimit->cap();
        if (null !== $cap && \count($rowLabels) > $cap && !$result->rowAxis->isTemporalPrimary()) {
            $rowWeights = [];
            foreach ($orderedRowKeys as $rowKey) {
                $weight = 0.0;
                foreach ($matrix->orderedColumnKeys as $colKey) {
                    $weight = max($weight, $matrix->valueFor($rowKey, $colKey, $result->visualMetricKey) ?? 0.0);
                }
                $rowWeights[] = $weight;
            }

            [$limitedRowLabels] = $this->primaryBucketLimiter->limit(
                $rowLabels,
                $rowWeights,
                [],
                $cap,
                includeRemainderBucket: false,
            );
            $limitedLabelSet = array_flip($limitedRowLabels);
            $orderedRowKeys = array_values(array_filter(
                $orderedRowKeys,
                static fn (string $rowKey): bool => isset($limitedLabelSet[$matrix->rowLabels[$rowKey]]),
            ));
        }

        $chartSeries = [];
        $columnKeys = [] !== $matrix->orderedColumnKeys
            ? $matrix->orderedColumnKeys
            : array_values(array_unique(array_map(
                static fn (\App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisResultRow $row): string => $row->seriesKey ?? '',
                $result->rows,
            )));

        foreach ($columnKeys as $colKey) {
            $points = [];
            foreach ($orderedRowKeys as $rowKey) {
                $row = $rowsByCell[$rowKey][$colKey] ?? null;
                if (!$row instanceof \App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisResultRow
                    || !$row->boxPlot instanceof BoxPlotStats) {
                    continue;
                }

                $points[] = [
                    'x' => $row->bucketLabel,
                    'y' => $row->boxPlot->apexValues(),
                ];
            }

            if ([] === $points) {
                continue;
            }

            $seriesLabel = $matrix->columnLabels[$colKey] ?? $colKey;
            foreach ($rowsByCell as $rowBuckets) {
                if (isset($rowBuckets[$colKey]) && null !== $rowBuckets[$colKey]->seriesLabel) {
                    $seriesLabel = $rowBuckets[$colKey]->seriesLabel;
                    break;
                }
            }

            $chartSeries[] = [
                'name' => $seriesLabel,
                'type' => 'boxPlot',
                'data' => $points,
            ];
        }

        $columnAxis = $result->columnAxis;

        return [
            'chartType' => 'boxPlot',
            'series' => $chartSeries,
            'boxLabels' => $this->boxLabels(),
            'multiSeries' => true,
            'xAxisLabel' => $this->dimensionLabels->axisLabel($result->rowAxis, $result->seasonalYears),
            'yAxisLabel' => $this->metricLabel($result->visualMetricKey, $result->measureKey),
            'seriesAxisLabel' => $columnAxis instanceof AnalysisAxisRef ? $this->dimensionLabels->axisLabel($columnAxis, $result->seasonalYears) : null,
            'valueFormat' => $this->metricFormat($result->visualMetricKey),
        ];
    }

    /**
     * Names the values of a box in the order of BoxPlotStats::apexValues(), with the labels of the results table.
     *
     * @return list<string>
     */
    private function boxLabels(): array
    {
        return array_map(
            fn (BoxPlotTableColumn $column): string => $this->translator->trans($column->labelTranslationKey(), [], 'statistics'),
            [BoxPlotTableColumn::Min, BoxPlotTableColumn::P25, BoxPlotTableColumn::Median, BoxPlotTableColumn::P75, BoxPlotTableColumn::Max],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function buildMultiSeriesSpec(AnalysisRunResult $result, PresentationConfig $presentation): array
    {
        $matrix = AnalysisMatrix::fromRunResult($result);

        $chartType = match ($presentation->chartType) {
            ChartPresentationType::Line => 'line',
            default => 'bar',
        };

        $labels = $matrix->chartLabels();
        $series = $matrix->chartSeries($result->visualMetricKey);
        [$labels, , $series] = $this->applyRowLimit($labels, [], $series, $presentation, $result->rowAxis);

        $spec = [
            'chartType' => $chartType,
            'labels' => $labels,
            'series' => $series,
            'valueLabel' => $this->metricLabel($result->visualMetricKey, $result->measureKey),
            'valueFormat' => $this->metricFormat($result->visualMetricKey),
            'percentScale' => 'percent' === $this->metricFormat($result->visualMetricKey),
        ];

        if (ChartPresentationType::GroupedBar === $presentation->chartType) {
            $spec['barGrouped'] = true;
        }

        if (ChartPresentationType::StackedBar === $presentation->chartType) {
            $spec['stacked'] = true;
        }

        $spec['xAxisLabel'] = $this->dimensionLabels->axisLabel($result->rowAxis, $result->seasonalYears);
        $spec['yAxisLabel'] = $this->metricLabel($result->visualMetricKey, $result->measureKey);

        return $spec;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildHeatmapSpec(AnalysisRunResult $result, PresentationConfig $presentation): array
    {
        $matrix = AnalysisMatrix::fromRunResult($result);
        $rowLabels = $matrix->chartLabels();
        $columnLabels = $matrix->heatmapColumnLabels();
        $matrixData = $matrix->heatmapMatrix($result->visualMetricKey);
        [$rowLabels, $matrixData] = $this->applyMatrixRowLimit(
            $rowLabels,
            $matrixData,
            $presentation,
            $result->rowAxis,
        );

        $columnAxis = $result->columnAxis;

        return [
            'chartType' => 'heatmap',
            'rowLabels' => $rowLabels,
            'columnLabels' => $columnLabels,
            'matrix' => $matrixData,
            'valueLabel' => $this->metricLabel($result->visualMetricKey, $result->measureKey),
            'valueFormat' => $this->metricFormat($result->visualMetricKey),
            'percentScale' => 'percent' === $this->metricFormat($result->visualMetricKey),
            'xAxisLabel' => $columnAxis instanceof AnalysisAxisRef ? $this->dimensionLabels->axisLabel($columnAxis, $result->seasonalYears) : null,
            'yAxisLabel' => $this->dimensionLabels->axisLabel($result->rowAxis, $result->seasonalYears),
        ];
    }

    /**
     * @param list<string>           $rowLabels
     * @param list<list<float|null>> $matrix
     *
     * @return array{0: list<string>, 1: list<list<float|null>>}
     */
    private function applyMatrixRowLimit(
        array $rowLabels,
        array $matrix,
        PresentationConfig $presentation,
        AnalysisAxisRef $rowAxis,
    ): array {
        if ($rowAxis->isTemporalPrimary()) {
            return [$rowLabels, $matrix];
        }

        $cap = $presentation->chartRowLimit->cap();
        if (null === $cap || \count($rowLabels) <= $cap) {
            return [$rowLabels, $matrix];
        }

        $rowTotals = array_map(
            array_sum(...),
            $matrix,
        );
        [$limitedLabels] = $this->primaryBucketLimiter->limit(
            $rowLabels,
            $rowTotals,
            [],
            $cap,
            includeRemainderBucket: false,
        );

        $limitedMatrix = [];
        foreach ($limitedLabels as $label) {
            $index = array_search($label, $rowLabels, true);
            if (false === $index) {
                continue;
            }
            $limitedMatrix[] = $matrix[$index];
        }

        return [$limitedLabels, $limitedMatrix];
    }

    /**
     * @param list<string>                                          $labels
     * @param list<int|float|null>                                  $values
     * @param list<array{name: string, data: list<int|float|null>}> $series
     *
     * @return array{0: list<string>, 1: list<int|float|null>, 2: list<array{name: string, data: list<int|float|null>}>}
     */
    private function applyRowLimit(
        array $labels,
        array $values,
        array $series,
        PresentationConfig $presentation,
        AnalysisAxisRef $rowAxis,
    ): array {
        if ($rowAxis->isTemporalPrimary()) {
            return [$labels, $values, $series];
        }

        $cap = $presentation->chartRowLimit->cap();
        if (null === $cap || \count($labels) <= $cap) {
            return [$labels, $values, $series];
        }

        return $this->primaryBucketLimiter->limit($labels, $values, $series, $cap, includeRemainderBucket: false);
    }

    private function metricLabel(AnalysisMetricKey $metricKey, ?string $measureKey = null): string
    {
        // Same label as the results table, the export and the edit form, so chart and table name a metric alike (#1408).
        return $this->metricLabels->label($metricKey, $measureKey);
    }

    private function metricFormat(AnalysisMetricKey $metricKey): string
    {
        if ($metricKey->isDistributionProfile()) {
            return $this->metricRegistry->get($this->profileRegistry->formatRegistryKeyFor($metricKey))->defaultFormat->value;
        }

        return $this->metricRegistry->get($this->metricKeyMapper->toRegistryKey($metricKey))->defaultFormat->value;
    }
}
