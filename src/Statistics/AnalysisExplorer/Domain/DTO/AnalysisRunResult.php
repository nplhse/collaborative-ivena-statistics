<?php

declare(strict_types=1);

namespace App\Statistics\AnalysisExplorer\Domain\DTO;

use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisMetricKey;
use App\Statistics\Application\TimeSeries\TimeSeriesDataLevel;

final readonly class AnalysisRunResult
{
    /** Bucket or series key of a total in {@see self::$suppressedLabels}. */
    public const string TOTAL = "\u{1E}";

    /** Metric key of a whole hidden cell in {@see self::$suppressedLabels}. */
    public const string ALL_METRICS = '*';

    /**
     * @param list<AnalysisMetricKey>               $metricKeys
     * @param list<AnalysisResultRow>               $rows
     * @param array<string, array<string, string>>  $suppressedLabels small cells hidden from the viewer (#1859): cell key
     *                                                                (see cellKey()) => metric value or ALL_METRICS =>
     *                                                                text shown instead; their values are null
     * @param list<string>                          $columnKeys       series keys in display order; when empty, the order
     *                                                                in which the rows name them
     * @param array<array-key, TimeSeriesDataLevel> $dataLevels       bucket => data level of a time axis in the rows (#2997)
     * @param string|null                           $seasonalYears    the years a seasonal axis adds up, for example `2016–2025`
     */
    public function __construct(
        public string $title,
        public array $metricKeys,
        public AnalysisMetricKey $visualMetricKey,
        public AnalysisAxisRef $rowAxis,
        public ?AnalysisAxisRef $columnAxis,
        public array $rows,
        public AnalysisTotals $totals,
        public array $suppressedLabels = [],
        public ?string $measureKey = null,
        public array $columnKeys = [],
        public array $dataLevels = [],
        public ?string $seasonalYears = null,
    ) {
    }

    public static function cellKey(string $bucket, ?string $seriesKey): string
    {
        return $bucket."\u{1F}".($seriesKey ?? '');
    }

    /**
     * The text shown instead of a hidden value: the whole cell, or only this metric (a rate with a small numerator).
     * Totals use TOTAL as bucket (column totals and the grand total) and as series (row totals, the grand total).
     */
    public function suppressedLabel(string $bucket, ?string $seriesKey, ?AnalysisMetricKey $metricKey = null): ?string
    {
        $cell = $this->suppressedLabels[self::cellKey($bucket, $seriesKey)] ?? [];

        return $cell[self::ALL_METRICS] ?? ($metricKey instanceof AnalysisMetricKey ? $cell[$metricKey->value] ?? null : null);
    }

    public function grandTotalSuppressedLabel(?AnalysisMetricKey $metricKey = null): ?string
    {
        return $this->suppressedLabel(self::TOTAL, self::TOTAL, $metricKey);
    }

    public function hasSuppressedCells(): bool
    {
        return [] !== $this->suppressedLabels;
    }

    /**
     * @param list<AnalysisResultRow>              $rows
     * @param array<string, array<string, string>> $suppressedLabels
     */
    public function withSuppression(array $rows, AnalysisTotals $totals, array $suppressedLabels): self
    {
        return new self(
            title: $this->title,
            metricKeys: $this->metricKeys,
            visualMetricKey: $this->visualMetricKey,
            rowAxis: $this->rowAxis,
            columnAxis: $this->columnAxis,
            rows: $rows,
            totals: $totals,
            suppressedLabels: $suppressedLabels,
            measureKey: $this->measureKey,
            columnKeys: $this->columnKeys,
            dataLevels: $this->dataLevels,
            seasonalYears: $this->seasonalYears,
        );
    }

    /**
     * @param list<AnalysisResultRow>               $rows
     * @param array<array-key, TimeSeriesDataLevel> $dataLevels
     */
    public function withDataLevels(array $rows, array $dataLevels, ?string $seasonalYears = null): self
    {
        return new self(
            title: $this->title,
            metricKeys: $this->metricKeys,
            visualMetricKey: $this->visualMetricKey,
            rowAxis: $this->rowAxis,
            columnAxis: $this->columnAxis,
            rows: $rows,
            totals: $this->totals,
            suppressedLabels: $this->suppressedLabels,
            measureKey: $this->measureKey,
            columnKeys: $this->columnKeys,
            dataLevels: $dataLevels,
            seasonalYears: $seasonalYears,
        );
    }

    public function dataLevel(string $bucket): TimeSeriesDataLevel
    {
        return $this->dataLevels[$bucket] ?? TimeSeriesDataLevel::Complete;
    }

    public function hasSeries(): bool
    {
        return $this->hasColumnAxis();
    }

    public function hasColumnAxis(): bool
    {
        return $this->columnAxis instanceof AnalysisAxisRef
            || array_any($this->rows, fn (AnalysisResultRow $row): bool => $row->hasSeries());
    }

    public function totalFor(AnalysisMetricKey $metricKey): int|float|null
    {
        return $this->totals->grandFor($metricKey);
    }

    public function primaryTotal(): float
    {
        $total = $this->totalFor($this->visualMetricKey);

        return null === $total ? 0.0 : (float) $total;
    }
}
