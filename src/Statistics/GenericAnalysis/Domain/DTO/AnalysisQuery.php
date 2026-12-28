<?php

declare(strict_types=1);

namespace App\Statistics\GenericAnalysis\Domain\DTO;

use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\Statistics\GenericAnalysis\Domain\Enum\AnalysisDataSource;
use App\Statistics\GenericAnalysis\Domain\Enum\HospitalPopulationMode;
use App\Statistics\GenericAnalysis\Domain\ReferenceComparison;

final readonly class AnalysisQuery
{
    /**
     * @param list<AnalysisFilter> $filters
     * @param list<string>         $metricKeys
     * @param list<int>            $referenceHospitalIds   reference hospitals of the comparison series (#1346); empty = none
     * @param list<int>            $excludedHospitalIds    hospitals left out of the result: the viewer's other own hospitals
     *                                                     in a reference comparison (#1859); empty = none
     * @param bool                 $validTransportTimeOnly only allocations with a valid transport time: the population of
     *                                                     transport-time box plots, for their cases per hospital (#2862)
     * @param string|null          $measureKey             only allocations with a valid value of this plugin measure (ADR 059)
     */
    public function __construct(
        public string $primaryDimensionKey,
        public StatisticsScopeCriteria $scopeCriteria,
        public StatisticsPeriodBounds $periodBounds,
        public ?string $seriesDimensionKey = null,
        public array $metricKeys = [],
        public ?string $visualMetricKey = null,
        public array $filters = [],
        public bool $includeNullBuckets = false,
        public AnalysisDataSource $dataSource = AnalysisDataSource::Allocations,
        public HospitalPopulationMode $hospitalPopulationMode = HospitalPopulationMode::All,
        public array $referenceHospitalIds = [],
        public array $excludedHospitalIds = [],
        public bool $validTransportTimeOnly = false,
        public ?string $measureKey = null,
    ) {
    }

    public function withValidTransportTimeOnly(): self
    {
        return clone($this, ['validTransportTimeOnly' => true]);
    }

    /**
     * Only allocations with a valid value of the plugin measure: the population of its box plot (ADR 059).
     */
    public function withMeasure(string $measureKey): self
    {
        return clone($this, ['measureKey' => $measureKey]);
    }

    public function withScopeCriteria(StatisticsScopeCriteria $scopeCriteria): self
    {
        return clone($this, ['scopeCriteria' => $scopeCriteria]);
    }

    /**
     * The reference comparison takes the series slot (#1346).
     *
     * @param list<int> $referenceHospitalIds
     */
    public function withReferenceSeries(array $referenceHospitalIds): self
    {
        return clone($this, ['seriesDimensionKey' => ReferenceComparison::DIMENSION_KEY, 'referenceHospitalIds' => $referenceHospitalIds]);
    }

    /**
     * @return list<string>
     */
    public function resolvedMetricKeys(): array
    {
        if ([] === $this->metricKeys) {
            return [$this->dataSource->defaultMetricKey()];
        }

        return $this->metricKeys;
    }

    public function resolvedVisualMetricKey(): string
    {
        $keys = $this->resolvedMetricKeys();
        $defaultKey = $this->dataSource->defaultMetricKey();

        if (null !== $this->visualMetricKey && \in_array($this->visualMetricKey, $keys, true)) {
            return $this->visualMetricKey;
        }

        if (\in_array($defaultKey, $keys, true)) {
            return $defaultKey;
        }

        return $keys[0];
    }
}
