<?php

declare(strict_types=1);

namespace App\Statistics\AnalysisExplorer\Application;

use App\Statistics\AnalysisExplorer\Application\DTO\AnalysisMatrix;
use App\Statistics\AnalysisExplorer\Domain\AnalysisViewConfig;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisAxisRef;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisResultRow;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisRunResult;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisTotals;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDimensionGrain;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisMetricKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\BoxPlotTableColumn;
use App\Statistics\AnalysisExplorer\Domain\Enum\TableLayout;
use App\Statistics\GenericAnalysis\Application\Export\TabularExportColumn;
use App\Statistics\GenericAnalysis\Application\Export\TabularExportDocument;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class ExplorerResultsTableExportBuilder
{
    public function __construct(
        private ExplorerDimensionLabel $dimensionLabels,
        private TranslatorInterface $translator,
        private ExplorerTablePercentHelper $percentHelper,
        private ExplorerMetricSummabilityPolicy $summabilityPolicy,
        private ExplorerMetricProfileRegistry $profileRegistry,
    ) {
    }

    public function build(AnalysisViewConfig $viewConfig, AnalysisRunResult $result): TabularExportDocument
    {
        if ($viewConfig->visualMetricKey->isDistributionProfile()) {
            return $this->buildDistributionFlatDocument($viewConfig, $result);
        }

        if (!$result->hasColumnAxis() || TableLayout::Flat === $viewConfig->presentation->tableLayout) {
            return $this->buildFlatDocument($viewConfig, $result);
        }

        return match ($viewConfig->presentation->tableLayout) {
            TableLayout::MatrixMetricsAsRows => $this->buildMatrixMetricsAsRowsDocument($viewConfig, $result),
            default => $this->buildMatrixDocument($viewConfig, $result),
        };
    }

    /**
     * A result withheld by the comparison rule (#1859): the header of an empty result, so no bucket label of the
     * withheld result reaches the file, and one notice row instead of figures, like the top lists (#1857).
     */
    public function buildWithheld(AnalysisViewConfig $viewConfig, AnalysisRunResult $result): TabularExportDocument
    {
        $document = $this->build($viewConfig, new AnalysisRunResult(
            title: $result->title,
            metricKeys: $result->metricKeys,
            visualMetricKey: $result->visualMetricKey,
            rowAxis: $result->rowAxis,
            columnAxis: $result->columnAxis,
            rows: [],
            totals: new AnalysisTotals([]),
            measureKey: $result->measureKey,
        ));
        $notice = array_fill(0, \count($document->headers), null);
        $notice[0] = $this->translator->trans('stats.comparison_withheld.export_notice', [], 'statistics');

        return new TabularExportDocument($document->headers, [$notice]);
    }

    private function buildFlatDocument(AnalysisViewConfig $viewConfig, AnalysisRunResult $result): TabularExportDocument
    {
        // The reference comparison (#1346): the same group labels as the explorer and the share within each group.
        $showsSeriesShare = $viewConfig->showsPercentOfSeries();
        $showPercent = $viewConfig->showsPercentOfTotal() || $showsSeriesShare;
        $countMetric = $this->countMetricForPercent($result);
        $hasSeries = $result->hasSeries();
        $headers = [
            new TabularExportColumn('row', $this->axisLabel($viewConfig->rowAxis)),
        ];
        if ($hasSeries) {
            $headers[] = new TabularExportColumn(
                'series',
                $viewConfig->hasReferenceComparison()
                    ? $this->translator->trans('stats.analysis_explorer.reference_comparison.group', [], 'statistics')
                    : $this->distributionSeriesAxisLabel($viewConfig, $result),
            );
        }
        foreach ($result->metricKeys as $metricKey) {
            if ($showPercent && $metricKey->isShareDisplay()) {
                continue;
            }

            $headers[] = new TabularExportColumn($metricKey->value, $this->metricLabel($metricKey));
            if ($showPercent && $this->summabilityPolicy->supportsPercentShare($metricKey)) {
                $headers[] = new TabularExportColumn(
                    $this->flatPercentColumnKey($metricKey, $countMetric),
                    $this->translator->trans($showsSeriesShare ? 'stats.analysis_explorer.export.percent_of_series' : 'stats.analysis_explorer.export.percent_of_total', [], 'statistics'),
                );
            }
        }

        $rows = [];
        foreach ($result->rows as $row) {
            $cells = [$row->bucketLabel];
            if ($hasSeries) {
                $cells[] = $row->seriesLabel ?? '';
            }
            foreach ($result->metricKeys as $metricKey) {
                if ($showPercent && $metricKey->isShareDisplay()) {
                    continue;
                }

                // Hidden cells (#1859) carry the same text as the table and no share.
                $suppressed = $result->suppressedLabel($row->bucket, $row->seriesKey, $metricKey);
                $cells[] = $suppressed ?? $row->valueFor($metricKey);
                if ($showPercent && $this->summabilityPolicy->supportsPercentShare($metricKey)) {
                    $cells[] = null !== $suppressed ? null : ($showsSeriesShare
                        ? ($metricKey === $countMetric ? $row->valueFor(AnalysisMetricKey::PercentOfSeries) : null)
                        : $this->resolveFlatPercentShare($row, $metricKey, $result, $countMetric));
                }
            }
            $rows[] = $cells;
        }

        $footerRows = [];
        if ([] !== $result->rows) {
            $footer = [$this->totalLabel()];
            if ($hasSeries) {
                $footer[] = '';
            }
            foreach ($result->metricKeys as $metricKey) {
                if ($showPercent && $metricKey->isShareDisplay()) {
                    continue;
                }

                $footer[] = $result->grandTotalSuppressedLabel($metricKey) ?? $result->totalFor($metricKey);
                if ($showPercent && $this->summabilityPolicy->supportsPercentShare($metricKey)) {
                    // Shares within each group add up per group; there is no share over all groups.
                    $footer[] = $showsSeriesShare ? null : 100.0;
                }
            }
            $footerRows[] = $footer;
        }

        return new TabularExportDocument($headers, $rows, $footerRows);
    }

    private function buildDistributionFlatDocument(AnalysisViewConfig $viewConfig, AnalysisRunResult $result): TabularExportDocument
    {
        $tableColumns = $this->profileRegistry->tableColumnsFor($viewConfig->visualMetricKey);
        $hasSeries = $result->hasSeries();
        $headers = [
            new TabularExportColumn('row', $this->axisLabel($viewConfig->rowAxis)),
        ];
        if ($hasSeries) {
            $headers[] = new TabularExportColumn(
                'series',
                $this->distributionSeriesAxisLabel($viewConfig, $result),
            );
        }
        foreach ($tableColumns as $column) {
            $headers[] = new TabularExportColumn(
                $column->value,
                $this->translator->trans($column->labelTranslationKey(), [], 'statistics'),
            );
        }

        $rows = [];
        foreach ($result->rows as $row) {
            $cells = [$row->bucketLabel];
            if ($hasSeries) {
                $cells[] = $row->seriesLabel ?? '';
            }
            $suppressed = $result->suppressedLabel($row->bucket, $row->seriesKey);
            foreach ($tableColumns as $column) {
                $cells[] = $suppressed ?? $this->rawBoxPlotColumnValue($column, $row->boxPlot);
            }
            $rows[] = $cells;
        }

        return new TabularExportDocument($headers, $rows);
    }

    private function distributionSeriesAxisLabel(AnalysisViewConfig $viewConfig, AnalysisRunResult $result): string
    {
        if ($viewConfig->columnAxis instanceof AnalysisAxisRef) {
            return $this->axisLabel($viewConfig->columnAxis);
        }

        if ($result->columnAxis instanceof AnalysisAxisRef) {
            return $this->axisLabel($result->columnAxis);
        }

        return $this->translator->trans('stats.analysis_explorer.edit.hospital_population', [], 'statistics');
    }

    private function rawBoxPlotColumnValue(BoxPlotTableColumn $column, ?\App\Statistics\AnalysisExplorer\Domain\DTO\BoxPlotStats $boxPlot): int|float|null
    {
        if (!$boxPlot instanceof \App\Statistics\AnalysisExplorer\Domain\DTO\BoxPlotStats) {
            return null;
        }

        return match ($column) {
            BoxPlotTableColumn::Count => $boxPlot->count,
            BoxPlotTableColumn::Min => $boxPlot->minimum,
            BoxPlotTableColumn::P25 => $boxPlot->p25,
            BoxPlotTableColumn::Median => $boxPlot->median,
            BoxPlotTableColumn::P75 => $boxPlot->p75,
            BoxPlotTableColumn::Max => $boxPlot->maximum,
        };
    }

    private function buildMatrixDocument(AnalysisViewConfig $viewConfig, AnalysisRunResult $result): TabularExportDocument
    {
        $visualMetricKey = $result->visualMetricKey;
        $summable = $this->summabilityPolicy->isSummable($visualMetricKey);
        $showPercent = $viewConfig->showsPercentOfTotal() && $summable;
        $matrix = AnalysisMatrix::fromRunResult($result);
        $headers = [
            new TabularExportColumn('row', $this->axisLabel($viewConfig->rowAxis)),
        ];
        foreach ($matrix->orderedColumnKeys as $colKey) {
            $headers[] = new TabularExportColumn($colKey, $matrix->columnLabels[$colKey]);
            if ($showPercent) {
                $headers[] = new TabularExportColumn(
                    $colKey.'_percent',
                    $matrix->columnLabels[$colKey].' '.$this->translator->trans('stats.analysis_explorer.export.percent_of_row', [], 'statistics'),
                );
            }
        }
        $headers[] = new TabularExportColumn('total', $this->totalLabel());
        if ($showPercent) {
            $headers[] = new TabularExportColumn(
                'total_percent',
                $this->totalLabel().' '.$this->translator->trans('stats.analysis_explorer.export.percent_of_total', [], 'statistics'),
            );
        }

        $grandTotal = $summable ? $result->totalFor($visualMetricKey) : null;
        $rows = [];
        foreach ($matrix->orderedRowKeys as $rowKey) {
            $cells = [$matrix->rowLabels[$rowKey]];
            $rowTotal = 0.0;
            $columnValues = [];
            foreach ($matrix->orderedColumnKeys as $colKey) {
                $value = $this->rawMatrixValue($matrix, $rowKey, $colKey, $visualMetricKey);
                $columnValues[] = [$colKey, $value];
                if ($summable) {
                    $rowTotal += null === $value ? 0.0 : (float) $value;
                }
            }
            // With hidden cells (#1859) the row total comes from before the suppression.
            $storedRowTotal = $result->totals->byRow[$rowKey][$visualMetricKey->value] ?? null;
            $rowTotal = null === $storedRowTotal ? $rowTotal : (float) $storedRowTotal;
            $rowTotalLabel = $result->suppressedLabel($rowKey, AnalysisRunResult::TOTAL, $visualMetricKey);

            foreach ($columnValues as [$colKey, $value]) {
                $suppressed = $result->suppressedLabel($rowKey, $colKey, $visualMetricKey);
                $cells[] = $suppressed ?? $value;
                if ($showPercent) {
                    $cells[] = null !== $suppressed || null !== $rowTotalLabel ? null : $this->percentHelper->percentOfRow($value, $rowTotal);
                }
            }

            $cells[] = $rowTotalLabel ?? ($summable ? $rowTotal : null);
            if ($showPercent) {
                $cells[] = null !== $rowTotalLabel ? null : $this->percentHelper->percentOfTotal($rowTotal, $grandTotal);
            }
            $rows[] = $cells;
        }

        $footerRows = [];
        if ([] !== $matrix->orderedRowKeys) {
            $footer = [$this->totalLabel()];
            foreach ($matrix->orderedColumnKeys as $colKey) {
                $columnTotal = $result->totals->byColumn[$colKey][$visualMetricKey->value] ?? null;
                $columnTotalLabel = $result->suppressedLabel(AnalysisRunResult::TOTAL, $colKey, $visualMetricKey);
                $footer[] = $columnTotalLabel ?? $columnTotal;
                if ($showPercent) {
                    $footer[] = null !== $columnTotalLabel ? null : $this->percentHelper->percentOfTotal($columnTotal, $grandTotal);
                }
            }
            $footer[] = $result->grandTotalSuppressedLabel($visualMetricKey) ?? $grandTotal;
            if ($showPercent) {
                $footer[] = 100.0;
            }
            $footerRows[] = $footer;
        }

        return new TabularExportDocument($headers, $rows, $footerRows);
    }

    private function buildMatrixMetricsAsRowsDocument(AnalysisViewConfig $viewConfig, AnalysisRunResult $result): TabularExportDocument
    {
        $showPercent = $viewConfig->showsPercentOfTotal();
        $matrix = AnalysisMatrix::fromRunResult($result);
        $metricKeys = array_values(array_filter(
            $result->metricKeys,
            static fn (AnalysisMetricKey $metricKey): bool => !$showPercent || AnalysisMetricKey::PercentOfTotal !== $metricKey,
        ));
        $headers = [
            new TabularExportColumn('row', $this->axisLabel($viewConfig->rowAxis)),
            new TabularExportColumn('metric', $this->translator->trans('stats.analysis_explorer.table.metric', [], 'statistics')),
        ];
        foreach ($matrix->orderedColumnKeys as $colKey) {
            $headers[] = new TabularExportColumn($colKey, $matrix->columnLabels[$colKey]);
            if ($showPercent) {
                $headers[] = new TabularExportColumn(
                    $colKey.'_percent',
                    $matrix->columnLabels[$colKey].' '.$this->translator->trans('stats.analysis_explorer.export.percent_of_row', [], 'statistics'),
                );
            }
        }

        $rows = [];
        foreach ($matrix->orderedRowKeys as $rowKey) {
            foreach ($metricKeys as $metricKey) {
                $cells = [
                    $matrix->rowLabels[$rowKey],
                    $this->metricLabel($metricKey),
                ];
                $rowTotal = 0.0;
                $columnValues = [];
                foreach ($matrix->orderedColumnKeys as $colKey) {
                    $value = $this->rawMatrixValue($matrix, $rowKey, $colKey, $metricKey);
                    $columnValues[] = [$colKey, $value];
                    $rowTotal += null === $value ? 0.0 : (float) $value;
                }
                $storedRowTotal = $result->totals->byRow[$rowKey][$metricKey->value] ?? null;
                $rowTotal = null === $storedRowTotal ? $rowTotal : (float) $storedRowTotal;

                foreach ($columnValues as [$colKey, $value]) {
                    $suppressed = $result->suppressedLabel($rowKey, $colKey, $metricKey);
                    $cells[] = $suppressed ?? $value;
                    if ($showPercent) {
                        $cells[] = null === $suppressed && $this->summabilityPolicy->supportsPercentShare($metricKey)
                            ? $this->percentHelper->percentOfRow($value, $rowTotal)
                            : null;
                    }
                }
                $rows[] = $cells;
            }
        }

        return new TabularExportDocument($headers, $rows);
    }

    private function rawMatrixValue(
        AnalysisMatrix $matrix,
        string $rowKey,
        string $colKey,
        AnalysisMetricKey $metricKey,
    ): int|float|null {
        return $matrix->cells[$rowKey][$colKey][$metricKey->value] ?? null;
    }

    private function axisLabel(AnalysisAxisRef $axis): string
    {
        if ($axis->isTemporalPrimary()) {
            return $this->temporalDimensionLabel($axis->resolvedGrain());
        }

        return $this->dimensionLabels->label($axis->dimensionKey);
    }

    private function temporalDimensionLabel(AnalysisDimensionGrain $grain): string
    {
        return match ($grain) {
            AnalysisDimensionGrain::Year => $this->translator->trans('stats.analysis_explorer.dimension.year', [], 'statistics'),
            AnalysisDimensionGrain::Quarter => $this->translator->trans('stats.analysis_explorer.dimension.quarter', [], 'statistics'),
            AnalysisDimensionGrain::Week => $this->translator->trans('stats.analysis_explorer.dimension.week', [], 'statistics'),
            AnalysisDimensionGrain::Day => $this->translator->trans('stats.analysis_explorer.dimension.day', [], 'statistics'),
            AnalysisDimensionGrain::Total => $this->translator->trans('stats.analysis_explorer.grain.total', [], 'statistics'),
            default => $this->translator->trans('stats.analysis_explorer.dimension.month', [], 'statistics'),
        };
    }

    private function metricLabel(AnalysisMetricKey $metricKey): string
    {
        $profile = $this->profileRegistry->profileFor($metricKey);
        if ($profile instanceof \App\Statistics\AnalysisExplorer\Domain\DTO\ExplorerMetricProfileDefinition) {
            return $this->translator->trans($profile->labelTranslationKey, [], 'statistics');
        }

        return $this->translator->trans('stats.analysis_explorer.metric.'.$metricKey->value, [], 'statistics');
    }

    private function totalLabel(): string
    {
        return $this->translator->trans('stats.analysis_explorer.table.footer_total', [], 'statistics');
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

    private function flatPercentColumnKey(AnalysisMetricKey $metricKey, ?AnalysisMetricKey $countMetric): string
    {
        if ($metricKey === $countMetric) {
            return 'percent_of_total';
        }

        return $metricKey->value.'_percent';
    }

    private function resolveFlatPercentShare(
        AnalysisResultRow $row,
        AnalysisMetricKey $metricKey,
        AnalysisRunResult $result,
        ?AnalysisMetricKey $countMetric,
    ): ?float {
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
}
