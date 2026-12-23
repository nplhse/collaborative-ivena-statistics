<?php

declare(strict_types=1);

namespace App\Statistics\AnalysisExplorer\Domain;

use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisAxisRef;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDataSourceKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisMetricKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\ExplorerHospitalPopulationMode;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\GenericAnalysis\Domain\DTO\AnalysisFilter;

final readonly class AnalysisViewConfig
{
    /**
     * @param list<AnalysisMetricKey> $metricKeys
     * @param list<AnalysisFilter>    $filters
     * @param list<int>               $referenceHospitalIds reference hospitals of the comparison (#1346); empty = none.
     *                                                      Stored as configured; the viewer-effective config comes
     *                                                      from ExplorerReferenceComparisonPolicy
     * @param string|null             $measureKey           the plugin measure of a measure box plot (ADR 059); set only
     *                                                      with the metric MeasureDistribution
     */
    public function __construct(
        public AnalysisDataSourceKey $dataSourceKey,
        public array $metricKeys,
        public AnalysisMetricKey $visualMetricKey,
        public AnalysisAxisRef $rowAxis,
        public ?AnalysisAxisRef $columnAxis,
        public StatisticsFilter $statisticsFilter,
        public PresentationConfig $presentation,
        public string $title,
        public ExplorerHospitalPopulationMode $hospitalPopulationMode = ExplorerHospitalPopulationMode::Participating,
        public array $filters = [],
        public array $referenceHospitalIds = [],
        public ?string $measureKey = null,
    ) {
    }

    public function showsPercentOfTotal(): bool
    {
        return \in_array(AnalysisMetricKey::PercentOfTotal, $this->metricKeys, true);
    }

    public function showsPercentOfSeries(): bool
    {
        return \in_array(AnalysisMetricKey::PercentOfSeries, $this->metricKeys, true);
    }

    public function hasReferenceComparison(): bool
    {
        return [] !== $this->referenceHospitalIds;
    }

    public function hasColumnAxis(): bool
    {
        return $this->columnAxis instanceof AnalysisAxisRef;
    }

    public function withStatisticsFilter(StatisticsFilter $statisticsFilter): self
    {
        return new self(
            dataSourceKey: $this->dataSourceKey,
            metricKeys: $this->metricKeys,
            visualMetricKey: $this->visualMetricKey,
            rowAxis: $this->rowAxis,
            columnAxis: $this->columnAxis,
            statisticsFilter: $statisticsFilter,
            presentation: $this->presentation,
            title: $this->title,
            hospitalPopulationMode: $this->hospitalPopulationMode,
            filters: $this->filters,
            referenceHospitalIds: $this->referenceHospitalIds,
            measureKey: $this->measureKey,
        );
    }

    /**
     * @param list<AnalysisFilter> $filters
     */
    public function withFilters(array $filters): self
    {
        return new self(
            dataSourceKey: $this->dataSourceKey,
            metricKeys: $this->metricKeys,
            visualMetricKey: $this->visualMetricKey,
            rowAxis: $this->rowAxis,
            columnAxis: $this->columnAxis,
            statisticsFilter: $this->statisticsFilter,
            presentation: $this->presentation,
            title: $this->title,
            hospitalPopulationMode: $this->hospitalPopulationMode,
            filters: $filters,
            referenceHospitalIds: $this->referenceHospitalIds,
            measureKey: $this->measureKey,
        );
    }

    public function withAxes(AnalysisAxisRef $rowAxis, ?AnalysisAxisRef $columnAxis): self
    {
        return new self(
            dataSourceKey: $this->dataSourceKey,
            metricKeys: $this->metricKeys,
            visualMetricKey: $this->visualMetricKey,
            rowAxis: $rowAxis,
            columnAxis: $columnAxis,
            statisticsFilter: $this->statisticsFilter,
            presentation: $this->presentation,
            title: $this->title,
            hospitalPopulationMode: $this->hospitalPopulationMode,
            filters: $this->filters,
            referenceHospitalIds: $this->referenceHospitalIds,
            measureKey: $this->measureKey,
        );
    }

    /**
     * @param list<AnalysisMetricKey> $metricKeys
     */
    public function withMetrics(array $metricKeys, AnalysisMetricKey $visualMetricKey): self
    {
        return new self(
            dataSourceKey: $this->dataSourceKey,
            metricKeys: $metricKeys,
            visualMetricKey: $visualMetricKey,
            rowAxis: $this->rowAxis,
            columnAxis: $this->columnAxis,
            statisticsFilter: $this->statisticsFilter,
            presentation: $this->presentation,
            title: $this->title,
            hospitalPopulationMode: $this->hospitalPopulationMode,
            filters: $this->filters,
            referenceHospitalIds: $this->referenceHospitalIds,
            measureKey: $this->measureKey,
        );
    }

    public function withPresentation(PresentationConfig $presentation): self
    {
        return new self(
            dataSourceKey: $this->dataSourceKey,
            metricKeys: $this->metricKeys,
            visualMetricKey: $this->visualMetricKey,
            rowAxis: $this->rowAxis,
            columnAxis: $this->columnAxis,
            statisticsFilter: $this->statisticsFilter,
            presentation: $presentation,
            title: $this->title,
            hospitalPopulationMode: $this->hospitalPopulationMode,
            filters: $this->filters,
            referenceHospitalIds: $this->referenceHospitalIds,
            measureKey: $this->measureKey,
        );
    }

    public function withTitle(string $title): self
    {
        return new self(
            dataSourceKey: $this->dataSourceKey,
            metricKeys: $this->metricKeys,
            visualMetricKey: $this->visualMetricKey,
            rowAxis: $this->rowAxis,
            columnAxis: $this->columnAxis,
            statisticsFilter: $this->statisticsFilter,
            presentation: $this->presentation,
            title: $title,
            hospitalPopulationMode: $this->hospitalPopulationMode,
            filters: $this->filters,
            referenceHospitalIds: $this->referenceHospitalIds,
            measureKey: $this->measureKey,
        );
    }

    public function withHospitalPopulationMode(ExplorerHospitalPopulationMode $hospitalPopulationMode): self
    {
        return new self(
            dataSourceKey: $this->dataSourceKey,
            metricKeys: $this->metricKeys,
            visualMetricKey: $this->visualMetricKey,
            rowAxis: $this->rowAxis,
            columnAxis: $this->columnAxis,
            statisticsFilter: $this->statisticsFilter,
            presentation: $this->presentation,
            title: $this->title,
            hospitalPopulationMode: $hospitalPopulationMode,
            filters: $this->filters,
            referenceHospitalIds: $this->referenceHospitalIds,
            measureKey: $this->measureKey,
        );
    }

    /**
     * @param list<int> $referenceHospitalIds
     */
    public function withReferenceHospitalIds(array $referenceHospitalIds): self
    {
        return new self(
            dataSourceKey: $this->dataSourceKey,
            metricKeys: $this->metricKeys,
            visualMetricKey: $this->visualMetricKey,
            rowAxis: $this->rowAxis,
            columnAxis: $this->columnAxis,
            statisticsFilter: $this->statisticsFilter,
            presentation: $this->presentation,
            title: $this->title,
            hospitalPopulationMode: $this->hospitalPopulationMode,
            filters: $this->filters,
            referenceHospitalIds: array_values(array_unique($referenceHospitalIds)),
            measureKey: $this->measureKey,
        );
    }

    public function withMeasure(?string $measureKey): self
    {
        return new self(
            dataSourceKey: $this->dataSourceKey,
            metricKeys: $this->metricKeys,
            visualMetricKey: $this->visualMetricKey,
            rowAxis: $this->rowAxis,
            columnAxis: $this->columnAxis,
            statisticsFilter: $this->statisticsFilter,
            presentation: $this->presentation,
            title: $this->title,
            hospitalPopulationMode: $this->hospitalPopulationMode,
            filters: $this->filters,
            referenceHospitalIds: $this->referenceHospitalIds,
            measureKey: $measureKey,
        );
    }
}
