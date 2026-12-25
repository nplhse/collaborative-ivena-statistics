<?php

declare(strict_types=1);

namespace App\Statistics\AnalysisExplorer\Application;

use App\Statistics\AnalysisExplorer\Application\DTO\AnalysisMatrix;
use App\Statistics\AnalysisExplorer\Application\DTO\ExplorerResultsTableMetricColumn;
use App\Statistics\AnalysisExplorer\Application\DTO\ExplorerResultsTableRow;
use App\Statistics\AnalysisExplorer\Application\DTO\ExplorerResultsTableViewModel;
use App\Statistics\AnalysisExplorer\Application\DTO\ExplorerValueState;
use App\Statistics\AnalysisExplorer\Domain\AnalysisViewConfig;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisAxisRef;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisResultRow;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisRunResult;
use App\Statistics\AnalysisExplorer\Domain\DTO\BoxPlotStats;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisMetricKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\BoxPlotTableColumn;
use App\Statistics\AnalysisExplorer\Domain\Enum\TableLayout;
use App\Statistics\Application\TimeSeries\TimeSeriesDataLevel;
use App\Statistics\GenericAnalysis\Application\MetricValueFormatter;
use App\Statistics\GenericAnalysis\Registry\DimensionRegistry;
use App\Statistics\GenericAnalysis\Registry\MetricRegistry;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class ExplorerResultsTablePresenter
{
    public function __construct(
        private ExplorerDimensionLabel $dimensionLabels,
        private TranslatorInterface $translator,
        private ExplorerMetricKeyMapper $metricKeyMapper,
        private MetricRegistry $metricRegistry,
        private MetricValueFormatter $metricValueFormatter,
        private ExplorerTablePercentHelper $percentHelper,
        private ExplorerMetricSummabilityPolicy $summabilityPolicy,
        private ExplorerMetricProfileRegistry $profileRegistry,
        private DimensionRegistry $dimensionRegistry,
    ) {
    }

    public function create(AnalysisViewConfig $viewConfig, AnalysisRunResult $result): ExplorerResultsTableViewModel
    {
        if ($viewConfig->visualMetricKey->isDistributionProfile()) {
            return $this->createDistributionFlatTable($viewConfig, $result);
        }

        if (!$result->hasColumnAxis() || TableLayout::Flat === $viewConfig->presentation->tableLayout) {
            return $this->createFlatTable($viewConfig, $result);
        }

        return match ($viewConfig->presentation->tableLayout) {
            TableLayout::MatrixMetricsAsRows => $this->createMatrixMetricsAsRowsTable($viewConfig, $result),
            default => $this->createMatrixTable($viewConfig, $result),
        };
    }

    private function createFlatTable(AnalysisViewConfig $viewConfig, AnalysisRunResult $result): ExplorerResultsTableViewModel
    {
        // The reference comparison (#1346) shows its groups as a column and the share within each group.
        $comparesReferences = $viewConfig->hasReferenceComparison();
        $showsSeriesShare = $viewConfig->showsPercentOfSeries();
        $showPercentOfTotal = $viewConfig->showsPercentOfTotal() || $showsSeriesShare;
        $visibleMetricKeys = $this->visibleMetricKeys($result->metricKeys, $showPercentOfTotal);
        $seriesAxis = $viewConfig->columnAxis ?? $result->columnAxis;
        $hasCombinationColumn = $seriesAxis instanceof AnalysisAxisRef || $comparesReferences;
        $seriesColumnLabel = $comparesReferences
            ? $this->translator->trans('stats.analysis_explorer.reference_comparison.group', [], 'statistics')
            : ($seriesAxis instanceof AnalysisAxisRef ? $this->dimensionLabels->axisLabel($seriesAxis, $result->seasonalYears) : '');
        $metricColumns = $this->metricColumns($visibleMetricKeys);
        if ($hasCombinationColumn) {
            array_unshift($metricColumns, new ExplorerResultsTableMetricColumn(
                key: 'series',
                label: $seriesColumnLabel,
            ));
        }
        $rows = [];

        foreach ($result->rows as $row) {
            $formattedMetricPercentValues = [];
            if ($showPercentOfTotal) {
                foreach ($visibleMetricKeys as $metricKey) {
                    if (!$this->summabilityPolicy->supportsPercentShare($metricKey)) {
                        continue;
                    }

                    $formattedMetricPercentValues[$metricKey->value] = $this->formatShare(
                        $showsSeriesShare
                            ? $this->seriesShare($row, $metricKey, $result)
                            : $this->resolveFlatPercentShare($row, $metricKey, $result),
                        $row->valueFor($metricKey),
                        null !== $result->grandTotalSuppressedLabel($metricKey),
                    );
                }
            }

            $formattedMetricValues = $this->formatRowValues($visibleMetricKeys, $row);
            $metricValues = $this->rawRowValues($visibleMetricKeys, $row->metricValues);
            // Hidden cells (#1859) show their text and no share.
            foreach ($visibleMetricKeys as $metricKey) {
                $suppressed = $result->suppressedLabel($row->bucket, $row->seriesKey, $metricKey);
                if (null !== $suppressed) {
                    $formattedMetricValues[$metricKey->value] = $suppressed;
                    unset($formattedMetricPercentValues[$metricKey->value]);
                }
            }
            if ($hasCombinationColumn) {
                $formattedMetricValues = ['series' => $row->seriesLabel ?? '—'] + $formattedMetricValues;
                $metricValues = ['series' => $this->seriesSortValue($row, $result)] + $metricValues;
            }

            $rows[] = new ExplorerResultsTableRow(
                bucketLabel: $row->bucketLabel,
                formattedMetricValues: $formattedMetricValues,
                metricValues: $metricValues,
                formattedMetricPercentValues: $formattedMetricPercentValues,
                incomplete: TimeSeriesDataLevel::Partial === $result->dataLevel($row->bucket),
                sortValue: $this->sortValue($row->bucket, $result),
            );
        }

        $formattedTotalsPercentValues = [];
        // Shares within each group add up to 100 % per group, not over all rows: no footer share then.
        if ($showPercentOfTotal && !$showsSeriesShare) {
            foreach ($visibleMetricKeys as $metricKey) {
                if (!$this->summabilityPolicy->supportsPercentShare($metricKey)) {
                    continue;
                }

                $formattedTotalsPercentValues[$metricKey->value] = $this->percentHelper->formatPercent(100.0);
            }
        }

        $formattedTotals = $this->formatTotals($result, $visibleMetricKeys);
        if ($hasCombinationColumn) {
            $formattedTotals = ['series' => ''] + $formattedTotals;
        }

        return new ExplorerResultsTableViewModel(
            primaryDimensionLabel: $this->dimensionLabels->axisLabel($viewConfig->rowAxis, $result->seasonalYears),
            metricColumns: $metricColumns,
            rows: $rows,
            formattedTotals: $formattedTotals,
            tableLayout: TableLayout::Flat,
            rowAxisLabel: $this->dimensionLabels->axisLabel($viewConfig->rowAxis, $result->seasonalYears),
            columnAxisLabel: $seriesColumnLabel,
            showPercentOfTotal: $showPercentOfTotal,
            formattedTotalsPercentValues: $formattedTotalsPercentValues,
            footerRowLabel: $this->footerRowLabel($visibleMetricKeys),
            hasSuppressedCells: $result->hasSuppressedCells(),
            seasonal: null !== $result->seasonalYears,
        );
    }

    private function createDistributionFlatTable(AnalysisViewConfig $viewConfig, AnalysisRunResult $result): ExplorerResultsTableViewModel
    {
        $tableColumns = $this->profileRegistry->tableColumnsFor($viewConfig->visualMetricKey);
        $hasSeries = $result->hasSeries();
        $metricColumns = [];
        if ($hasSeries) {
            $metricColumns[] = new ExplorerResultsTableMetricColumn(
                key: 'series',
                label: $this->distributionSeriesAxisLabel($viewConfig, $result),
            );
        }
        foreach ($tableColumns as $column) {
            $metricColumns[] = new ExplorerResultsTableMetricColumn(
                key: $column->value,
                label: $this->translator->trans($column->labelTranslationKey(), [], 'statistics'),
            );
        }

        $rows = [];
        foreach ($result->rows as $row) {
            $formattedMetricValues = $this->formatBoxPlotRowValues($tableColumns, $row->boxPlot, $viewConfig->visualMetricKey);
            $metricValues = $this->rawBoxPlotRowValues($tableColumns, $row->boxPlot);
            $suppressed = $result->suppressedLabel($row->bucket, $row->seriesKey);
            if (null !== $suppressed) {
                $formattedMetricValues = array_fill_keys(array_keys($formattedMetricValues), $suppressed);
            }
            if ($hasSeries) {
                $formattedMetricValues = ['series' => $row->seriesLabel ?? '—'] + $formattedMetricValues;
                $metricValues = ['series' => $this->seriesSortValue($row, $result)] + $metricValues;
            }

            $rows[] = new ExplorerResultsTableRow(
                bucketLabel: $row->bucketLabel,
                formattedMetricValues: $formattedMetricValues,
                metricValues: $metricValues,
                sortValue: $this->sortValue($row->bucket, $result),
            );
        }

        return new ExplorerResultsTableViewModel(
            primaryDimensionLabel: $this->dimensionLabels->axisLabel($viewConfig->rowAxis, $result->seasonalYears),
            metricColumns: $metricColumns,
            rows: $rows,
            formattedTotals: [],
            tableLayout: TableLayout::Flat,
            rowAxisLabel: $this->dimensionLabels->axisLabel($viewConfig->rowAxis, $result->seasonalYears),
            columnAxisLabel: $hasSeries ? $this->distributionSeriesAxisLabel($viewConfig, $result) : '',
            showPercentOfTotal: false,
            formattedTotalsPercentValues: [],
            hasSuppressedCells: $result->hasSuppressedCells(),
            seasonal: null !== $result->seasonalYears,
        );
    }

    private function distributionSeriesAxisLabel(AnalysisViewConfig $viewConfig, AnalysisRunResult $result): string
    {
        if ($viewConfig->columnAxis instanceof AnalysisAxisRef) {
            return $this->dimensionLabels->axisLabel($viewConfig->columnAxis, $result->seasonalYears);
        }

        if ($result->columnAxis instanceof AnalysisAxisRef) {
            return $this->dimensionLabels->axisLabel($result->columnAxis, $result->seasonalYears);
        }

        return $this->translator->trans('stats.analysis_explorer.edit.hospital_population', [], 'statistics');
    }

    /**
     * @param list<BoxPlotTableColumn> $tableColumns
     *
     * @return array<string, string|ExplorerValueState>
     */
    private function formatBoxPlotRowValues(array $tableColumns, ?BoxPlotStats $boxPlot, AnalysisMetricKey $visualMetricKey): array
    {
        $formatted = [];
        foreach ($tableColumns as $column) {
            $formatted[$column->value] = $this->formatBoxPlotColumnValue($column, $boxPlot, $visualMetricKey);
        }

        return $formatted;
    }

    private function formatBoxPlotColumnValue(BoxPlotTableColumn $column, ?BoxPlotStats $boxPlot, AnalysisMetricKey $visualMetricKey): string|ExplorerValueState
    {
        $value = match ($column) {
            BoxPlotTableColumn::Count => $boxPlot?->count,
            BoxPlotTableColumn::Min => $boxPlot?->minimum,
            BoxPlotTableColumn::P25 => $boxPlot?->p25,
            BoxPlotTableColumn::Median => $boxPlot?->median,
            BoxPlotTableColumn::P75 => $boxPlot?->p75,
            BoxPlotTableColumn::Max => $boxPlot?->maximum,
        };

        if (null === $value) {
            return ExplorerValueState::Missing;
        }

        if (BoxPlotTableColumn::Count === $column) {
            return (string) $value;
        }

        return $this->metricValueFormatter->format(
            $this->metricRegistry->get($this->profileRegistry->formatRegistryKeyFor($visualMetricKey)),
            $value,
        );
    }

    private function createMatrixTable(AnalysisViewConfig $viewConfig, AnalysisRunResult $result): ExplorerResultsTableViewModel
    {
        $visualMetricKey = $result->visualMetricKey;
        $summable = $this->summabilityPolicy->isSummable($visualMetricKey);
        $showPercentOfTotal = $viewConfig->showsPercentOfTotal() && $summable;
        $matrix = AnalysisMatrix::fromRunResult($result);
        $metricColumns = $this->metricColumns([$visualMetricKey]);
        $columnLabels = $matrix->heatmapColumnLabels();
        $grandTotal = $summable ? $result->totalFor($visualMetricKey) : null;
        $grandTotalHidden = null !== $result->grandTotalSuppressedLabel($visualMetricKey);
        $rows = [];
        $columnTotals = [];

        foreach ($matrix->orderedRowKeys as $rowKey) {
            $seriesValues = [];
            $formattedSeriesValues = [];
            $formattedSeriesPercentValues = [];
            $rowTotal = 0.0;

            foreach ($matrix->orderedColumnKeys as $colKey) {
                $value = $matrix->valueFor($rowKey, $colKey, $visualMetricKey);
                $label = $matrix->columnLabels[$colKey];
                $seriesValues[$label] = $value;
                $formattedSeriesValues[$label] = $result->suppressedLabel($rowKey, $colKey, $visualMetricKey)
                    ?? $this->formatMetricValue($visualMetricKey, $value, $matrix->stateFor($rowKey, $colKey, $visualMetricKey));
                if ($summable) {
                    $rowTotal += $value ?? 0.0;
                    $columnTotals[$label] = ($columnTotals[$label] ?? 0.0) + ($value ?? 0.0);
                }
            }
            // With hidden cells (#1859) the totals come from before the suppression: the shown cells do not add up.
            $rowTotal = $this->totalOrSum($result->totals->byRow[$rowKey][$visualMetricKey->value] ?? null, $rowTotal);
            $rowTotalLabel = $result->suppressedLabel($rowKey, AnalysisRunResult::TOTAL, $visualMetricKey);
            $missing = TimeSeriesDataLevel::Missing === $result->dataLevel($rowKey);

            if ($showPercentOfTotal) {
                foreach ($matrix->orderedColumnKeys as $colKey) {
                    $label = $matrix->columnLabels[$colKey];
                    $value = $seriesValues[$label];
                    $formattedSeriesPercentValues[$label] = null !== $result->suppressedLabel($rowKey, $colKey, $visualMetricKey) || null !== $rowTotalLabel
                        ? ''
                        : $this->formatShare($this->percentHelper->percentOfRow($value, $rowTotal), $value);
                }
            }

            $rows[] = new ExplorerResultsTableRow(
                bucketLabel: $matrix->rowLabels[$rowKey],
                formattedMetricValues: [
                    $visualMetricKey->value => $this->formatMetricValue($visualMetricKey, $summable && !$missing ? $rowTotal : null),
                ],
                seriesValues: $seriesValues,
                formattedSeriesValues: $formattedSeriesValues,
                formattedRowTotal: $rowTotalLabel ?? $this->formatMetricValue($visualMetricKey, $summable && !$missing ? $rowTotal : null),
                rowTotal: $summable && null === $rowTotalLabel ? $rowTotal : 0.0,
                formattedSeriesPercentValues: $formattedSeriesPercentValues,
                formattedRowTotalPercent: $showPercentOfTotal && null === $rowTotalLabel && !$missing
                    ? $this->formatShare($this->percentHelper->percentOfTotal($rowTotal, (float) $grandTotal), $rowTotal, $grandTotalHidden)
                    : '',
                incomplete: TimeSeriesDataLevel::Partial === $result->dataLevel($rowKey),
                sortValue: $this->sortValue($rowKey, $result),
            );
        }

        $formattedSeriesTotals = [];
        $formattedSeriesFooterPercentValues = [];
        foreach ($matrix->orderedColumnKeys as $colKey) {
            $seriesLabel = $matrix->columnLabels[$colKey];
            $columnTotal = $summable
                ? $this->totalOrSum($result->totals->byColumn[$colKey][$visualMetricKey->value] ?? null, (float) ($columnTotals[$seriesLabel] ?? 0))
                : null;
            $columnTotalLabel = $result->suppressedLabel(AnalysisRunResult::TOTAL, $colKey, $visualMetricKey);
            $formattedSeriesTotals[$seriesLabel] = $columnTotalLabel ?? $this->formatMetricValue(
                $visualMetricKey,
                $columnTotal,
            );
            if ($showPercentOfTotal && null === $columnTotalLabel) {
                $formattedSeriesFooterPercentValues[$seriesLabel] = $this->formatShare(
                    $this->percentHelper->percentOfTotal($columnTotal, (float) $grandTotal),
                    $columnTotal,
                    $grandTotalHidden,
                );
            }
        }

        return new ExplorerResultsTableViewModel(
            primaryDimensionLabel: $this->dimensionLabels->axisLabel($viewConfig->rowAxis, $result->seasonalYears),
            metricColumns: $metricColumns,
            rows: $rows,
            formattedTotals: $this->formatTotals($result, [$visualMetricKey]),
            hasSeries: true,
            seriesLabels: $columnLabels,
            formattedSeriesTotals: $formattedSeriesTotals,
            formattedGrandTotal: $result->grandTotalSuppressedLabel($visualMetricKey) ?? $this->formatMetricValue($visualMetricKey, $grandTotal),
            tableLayout: TableLayout::Matrix,
            rowAxisLabel: $this->dimensionLabels->axisLabel($viewConfig->rowAxis, $result->seasonalYears),
            columnAxisLabel: $viewConfig->columnAxis instanceof AnalysisAxisRef
                ? $this->dimensionLabels->axisLabel($viewConfig->columnAxis, $result->seasonalYears)
                : '',
            showPercentOfTotal: $showPercentOfTotal,
            formattedSeriesFooterPercentValues: $formattedSeriesFooterPercentValues,
            formattedGrandTotalPercent: $showPercentOfTotal
                ? $this->percentHelper->formatPercent(100.0)
                : '',
            hasSuppressedCells: $result->hasSuppressedCells(),
            seasonal: null !== $result->seasonalYears,
        );
    }

    private function createMatrixMetricsAsRowsTable(AnalysisViewConfig $viewConfig, AnalysisRunResult $result): ExplorerResultsTableViewModel
    {
        $showPercentOfTotal = $viewConfig->showsPercentOfTotal();
        $matrix = AnalysisMatrix::fromRunResult($result);
        $columnLabels = $matrix->heatmapColumnLabels();
        $metricKeys = $this->visibleMetricKeys($result->metricKeys, $showPercentOfTotal);
        $rows = [];

        foreach ($matrix->orderedRowKeys as $rowKey) {
            foreach ($metricKeys as $metricKey) {
                $seriesValues = [];
                $formattedSeriesValues = [];
                $formattedSeriesPercentValues = [];
                $rowTotal = 0.0;

                foreach ($matrix->orderedColumnKeys as $colKey) {
                    $rowTotal += $matrix->valueFor($rowKey, $colKey, $metricKey) ?? 0.0;
                }
                $rowTotal = $this->totalOrSum($result->totals->byRow[$rowKey][$metricKey->value] ?? null, $rowTotal);

                foreach ($matrix->orderedColumnKeys as $colKey) {
                    $label = $matrix->columnLabels[$colKey];
                    $value = $matrix->valueFor($rowKey, $colKey, $metricKey);
                    $seriesValues[$label] = $value;
                    $suppressed = $result->suppressedLabel($rowKey, $colKey, $metricKey);
                    $formattedSeriesValues[$label] = $suppressed
                        ?? $this->formatMetricValue($metricKey, $value, $matrix->stateFor($rowKey, $colKey, $metricKey));
                    if (null === $suppressed && $showPercentOfTotal && $this->summabilityPolicy->supportsPercentShare($metricKey)) {
                        $formattedSeriesPercentValues[$label] = $this->formatShare(
                            $this->percentHelper->percentOfRow($value, $rowTotal),
                            $value,
                            null !== $result->suppressedLabel($rowKey, AnalysisRunResult::TOTAL, $metricKey),
                        );
                    }
                }

                $rows[] = new ExplorerResultsTableRow(
                    bucketLabel: $matrix->rowLabels[$rowKey],
                    formattedMetricValues: [],
                    seriesValues: $seriesValues,
                    formattedSeriesValues: $formattedSeriesValues,
                    metricSubRowLabel: $this->metricLabel($metricKey),
                    formattedSeriesPercentValues: $formattedSeriesPercentValues,
                    incomplete: TimeSeriesDataLevel::Partial === $result->dataLevel($rowKey),
                    sortValue: $this->sortValue($rowKey, $result),
                );
            }
        }

        return new ExplorerResultsTableViewModel(
            primaryDimensionLabel: $this->dimensionLabels->axisLabel($viewConfig->rowAxis, $result->seasonalYears),
            metricColumns: [],
            rows: $rows,
            formattedTotals: $this->formatTotals($result, $metricKeys),
            hasSeries: true,
            seriesLabels: $columnLabels,
            tableLayout: TableLayout::MatrixMetricsAsRows,
            rowAxisLabel: $this->dimensionLabels->axisLabel($viewConfig->rowAxis, $result->seasonalYears),
            columnAxisLabel: $viewConfig->columnAxis instanceof AnalysisAxisRef
                ? $this->dimensionLabels->axisLabel($viewConfig->columnAxis, $result->seasonalYears)
                : '',
            hasMetricSubRows: true,
            showPercentOfTotal: $showPercentOfTotal,
            hasSuppressedCells: $result->hasSuppressedCells(),
            seasonal: null !== $result->seasonalYears,
        );
    }

    /**
     * @param list<AnalysisMetricKey> $metricKeys
     *
     * @return list<AnalysisMetricKey>
     */
    private function visibleMetricKeys(array $metricKeys, bool $showPercentOfTotal): array
    {
        if (!$showPercentOfTotal) {
            return $metricKeys;
        }

        return array_values(array_filter(
            $metricKeys,
            static fn (AnalysisMetricKey $metricKey): bool => !$metricKey->isShareDisplay(),
        ));
    }

    /**
     * @param list<AnalysisMetricKey> $metricKeys
     *
     * @return list<ExplorerResultsTableMetricColumn>
     */
    private function metricColumns(array $metricKeys): array
    {
        $columns = [];
        foreach ($metricKeys as $metricKey) {
            $columns[] = new ExplorerResultsTableMetricColumn(
                key: $metricKey->value,
                label: $this->metricLabel($metricKey),
                footerLabel: $this->footerLabelForMetric($metricKey),
            );
        }

        return $columns;
    }

    /**
     * @param list<AnalysisMetricKey> $metricKeys
     *
     * @return array<string, string|ExplorerValueState>
     */
    private function formatRowValues(array $metricKeys, AnalysisResultRow $row): array
    {
        $formatted = [];
        foreach ($metricKeys as $metricKey) {
            $formatted[$metricKey->value] = $this->formatMetricValue(
                $metricKey,
                $row->valueFor($metricKey),
                $row->hasMetric($metricKey) ? ExplorerValueState::Missing : ExplorerValueState::NotApplicable,
            );
        }

        return $formatted;
    }

    /**
     * @param list<AnalysisMetricKey>       $metricKeys
     * @param array<string, int|float|null> $values
     *
     * @return array<string, int|float|null>
     */
    private function rawRowValues(array $metricKeys, array $values): array
    {
        $raw = [];
        foreach ($metricKeys as $metricKey) {
            $raw[$metricKey->value] = $values[$metricKey->value] ?? null;
        }

        return $raw;
    }

    /**
     * @param list<BoxPlotTableColumn> $tableColumns
     *
     * @return array<string, int|float|null>
     */
    private function rawBoxPlotRowValues(array $tableColumns, ?BoxPlotStats $boxPlot): array
    {
        if (!$boxPlot instanceof BoxPlotStats) {
            return [];
        }

        $raw = [];
        foreach ($tableColumns as $column) {
            $raw[$column->value] = match ($column) {
                BoxPlotTableColumn::Count => $boxPlot->count,
                BoxPlotTableColumn::Min => $boxPlot->minimum,
                BoxPlotTableColumn::P25 => $boxPlot->p25,
                BoxPlotTableColumn::Median => $boxPlot->median,
                BoxPlotTableColumn::P75 => $boxPlot->p75,
                BoxPlotTableColumn::Max => $boxPlot->maximum,
            };
        }

        return $raw;
    }

    /**
     * @param list<AnalysisMetricKey> $visibleMetricKeys
     *
     * @return array<string, string|ExplorerValueState>
     */
    private function formatTotals(AnalysisRunResult $result, array $visibleMetricKeys): array
    {
        $formatted = [];
        foreach ($visibleMetricKeys as $metricKey) {
            $formatted[$metricKey->value] = $result->grandTotalSuppressedLabel($metricKey) ?? $this->formatMetricValue(
                $metricKey,
                $result->totalFor($metricKey),
            );
        }

        return $formatted;
    }

    /**
     * The total computed before hidden cells were nulled (#1859), or the sum of the shown values without one.
     */
    private function totalOrSum(int|float|null $total, float $sum): float
    {
        return null === $total ? $sum : (float) $total;
    }

    /**
     * A total without a value is missing: it is not computed for rates and means.
     */
    private function formatMetricValue(
        AnalysisMetricKey $metricKey,
        int|float|null $value,
        ExplorerValueState $stateWithoutValue = ExplorerValueState::Missing,
    ): string|ExplorerValueState {
        if (null === $value) {
            return $stateWithoutValue;
        }

        $registryKey = $this->metricKeyMapper->toRegistryKey($metricKey);

        return $this->metricValueFormatter->format(
            $this->metricRegistry->get($registryKey),
            $value,
        );
    }

    /**
     * Without a share the denominator is 0, so the share is not applicable. It is left out when the value itself does
     * not exist, or when the denominator is hidden: "not applicable" would say that it is 0.
     */
    private function formatShare(?float $share, int|float|null $value, bool $denominatorHidden = false): string|ExplorerValueState
    {
        if (null !== $share) {
            return $this->percentHelper->formatPercent($share);
        }

        return null === $value || $denominatorHidden ? '' : ExplorerValueState::NotApplicable;
    }

    private function metricLabel(AnalysisMetricKey $metricKey): string
    {
        $profile = $this->profileRegistry->profileFor($metricKey);
        if ($profile instanceof \App\Statistics\AnalysisExplorer\Domain\DTO\ExplorerMetricProfileDefinition) {
            return $this->translator->trans($profile->labelTranslationKey, [], 'statistics');
        }

        return $this->translator->trans('stats.analysis_explorer.metric.'.$metricKey->value, [], 'statistics');
    }

    private function countMetricForPercent(AnalysisRunResult $result): ?AnalysisMetricKey
    {
        foreach ([AnalysisMetricKey::AllocationCount, AnalysisMetricKey::HospitalCount] as $metricKey) {
            if (\in_array($metricKey, $result->metricKeys, true)) {
                return $metricKey;
            }
        }

        return null;
    }

    /**
     * Share of the row within its series, computed on the full result before display limits (#1346). Only the count
     * distribution carries it; null for a series without cases.
     */
    private function seriesShare(AnalysisResultRow $row, AnalysisMetricKey $metricKey, AnalysisRunResult $result): ?float
    {
        if ($metricKey !== $this->countMetricForPercent($result)) {
            return null;
        }

        $share = $row->valueFor(AnalysisMetricKey::PercentOfSeries);

        return null === $share ? null : (float) $share;
    }

    private function resolveFlatPercentShare(
        AnalysisResultRow $row,
        AnalysisMetricKey $metricKey,
        AnalysisRunResult $result,
    ): ?float {
        $countMetric = $this->countMetricForPercent($result);
        if ($metricKey === $countMetric) {
            $sqlPercent = $row->valueFor(AnalysisMetricKey::PercentOfTotal);
            if (null !== $sqlPercent) {
                return (float) $sqlPercent;
            }
        }

        return $this->percentHelper->percentOfTotal(
            $row->valueFor($metricKey),
            $result->totalFor($metricKey),
        );
    }

    /**
     * @param list<AnalysisMetricKey> $visibleMetricKeys
     */
    private function footerRowLabel(array $visibleMetricKeys): string
    {
        if (1 !== \count($visibleMetricKeys)) {
            return '';
        }

        return $this->footerLabelForMetric($visibleMetricKeys[0]);
    }

    private function footerLabelForMetric(AnalysisMetricKey $metricKey): string
    {
        return match ($metricKey) {
            AnalysisMetricKey::AvgBeds,
            AnalysisMetricKey::AvgAllocationsPerHospital => $this->translator->trans('stats.analysis_explorer.table.footer_average', [], 'statistics'),
            AnalysisMetricKey::MinBeds,
            AnalysisMetricKey::MinAllocations => $this->translator->trans('stats.analysis_explorer.table.footer_minimum', [], 'statistics'),
            AnalysisMetricKey::MaxBeds,
            AnalysisMetricKey::MaxAllocations => $this->translator->trans('stats.analysis_explorer.table.footer_maximum', [], 'statistics'),
            default => $this->translator->trans('stats.analysis_explorer.table.footer_total', [], 'statistics'),
        };
    }

    private function sortValue(string $bucket, AnalysisRunResult $result): ?string
    {
        return $result->rowAxis->isTemporalPrimary() ? $bucket : $this->bucketPosition($result->rowAxis, $bucket);
    }

    private function seriesSortValue(AnalysisResultRow $row, AnalysisRunResult $result): string
    {
        $position = $result->columnAxis instanceof AnalysisAxisRef ? $this->bucketPosition($result->columnAxis, (string) $row->seriesKey) : null;

        return $position ?? $row->seriesLabel ?? '';
    }

    private function bucketPosition(AnalysisAxisRef $axis, string $bucket): ?string
    {
        $position = array_search($bucket, $this->dimensionRegistry->get($axis->toRegistryKey())->bucketOrder, true);

        return false === $position ? null : (string) $position;
    }
}
