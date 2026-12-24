<?php

declare(strict_types=1);

namespace App\Statistics\AnalysisExplorer\Domain\Enum;

enum AnalysisMetricKey: string
{
    case AllocationCount = 'allocation_count';
    case PercentOfTotal = 'percent_of_total';
    /** Share within each series of the reference comparison (#1346); only valid while the comparison is effective. */
    case PercentOfSeries = 'percent_of_series';
    case ResusRate = 'resus_rate';
    case CprRate = 'cpr_rate';
    case ShockRate = 'shock_rate';
    case VentilationRate = 'ventilation_rate';
    case CathlabRate = 'cathlab_rate';
    case PregnancyRate = 'pregnancy_rate';
    case WorkAccidentRate = 'work_accident_rate';
    case WithPhysicianRate = 'with_physician_rate';
    case PrevalenceRate = 'prevalence_rate';
    case InfectionRate = 'infection_rate';
    case MeanTransportTime = 'mean_transport_time';
    case MedianTransportTime = 'median_transport_time';
    case P25TransportTime = 'p25_transport_time';
    case P75TransportTime = 'p75_transport_time';
    case P90TransportTime = 'p90_transport_time';
    case HospitalCount = 'hospital_count';
    case SumBeds = 'sum_beds';
    case AvgBeds = 'avg_beds';
    case MinBeds = 'min_beds';
    case MaxBeds = 'max_beds';
    case TotalAllocations = 'total_allocations';
    case AvgAllocationsPerHospital = 'avg_allocations_per_hospital';
    case MinAllocations = 'min_allocations';
    case MaxAllocations = 'max_allocations';
    case BedsDistribution = 'beds_distribution';
    case AllocationsPerHospitalDistribution = 'allocations_per_hospital_distribution';
    case TransportTimeDistribution = 'transport_time_distribution';
    case TransportTimePerHospitalDistribution = 'transport_time_per_hospital_distribution';
    /** The box plot of a plugin measure (ADR 059); the measure itself is the config's `measureKey`. */
    case MeasureDistribution = 'measure_distribution';

    public function registryKey(): string
    {
        return match ($this) {
            self::AllocationCount => 'count',
            default => $this->value,
        };
    }

    public function metricCategory(): ExplorerMetricCategory
    {
        return match ($this) {
            self::AllocationCount, self::HospitalCount => ExplorerMetricCategory::Count,
            self::PercentOfTotal, self::PercentOfSeries => ExplorerMetricCategory::Distribution,
            self::ResusRate,
            self::CprRate,
            self::ShockRate,
            self::VentilationRate,
            self::CathlabRate,
            self::PregnancyRate,
            self::WorkAccidentRate,
            self::WithPhysicianRate,
            self::PrevalenceRate,
            self::InfectionRate => ExplorerMetricCategory::Rate,
            self::MeanTransportTime,
            self::MedianTransportTime,
            self::P25TransportTime,
            self::P75TransportTime,
            self::P90TransportTime => ExplorerMetricCategory::Statistical,
            self::SumBeds,
            self::AvgBeds,
            self::MinBeds,
            self::MaxBeds,
            self::TotalAllocations,
            self::AvgAllocationsPerHospital,
            self::MinAllocations,
            self::MaxAllocations => ExplorerMetricCategory::NumericAggregate,
            self::BedsDistribution,
            self::AllocationsPerHospitalDistribution,
            self::TransportTimeDistribution,
            self::TransportTimePerHospitalDistribution,
            self::MeasureDistribution => ExplorerMetricCategory::DistributionProfile,
        };
    }

    /**
     * Counts and sums: they add up over cells and are 0 without cases. Rates, means and extremes are not defined then.
     */
    public function isAdditive(): bool
    {
        return \in_array($this->metricCategory(), [ExplorerMetricCategory::Count, ExplorerMetricCategory::Distribution], true)
            || self::SumBeds === $this
            || self::TotalAllocations === $this;
    }

    /**
     * The share displays ("show percent"): of the total, or within each series of the reference comparison.
     */
    public function isShareDisplay(): bool
    {
        return self::PercentOfTotal === $this || self::PercentOfSeries === $this;
    }

    /**
     * The analysis shows how many cases or hospitals there are; a share display is another view of that count.
     */
    public function isCaseCount(): bool
    {
        return ExplorerMetricCategory::Count === $this->metricCategory() || $this->isShareDisplay();
    }

    /**
     * Allocation figures of the hospitals data source: they describe only hospitals with allocations in the period (#2821).
     */
    public function isHospitalAllocationFigure(): bool
    {
        return \in_array($this, [
            self::TotalAllocations,
            self::AvgAllocationsPerHospital,
            self::MinAllocations,
            self::MaxAllocations,
            self::AllocationsPerHospitalDistribution,
            self::TransportTimePerHospitalDistribution,
        ], true);
    }

    public function isDistributionProfile(): bool
    {
        return ExplorerMetricCategory::DistributionProfile === $this->metricCategory();
    }

    public function isChartable(): bool
    {
        return ExplorerMetricCategory::Statistical !== $this->metricCategory();
    }

    public function isEnabledInStepOne(): bool
    {
        return ExplorerMetricCategory::Statistical !== $this->metricCategory();
    }

    /**
     * @return list<self>
     */
    public static function allocationsCatalog(): array
    {
        return [
            self::AllocationCount,
            self::PercentOfTotal,
            self::PercentOfSeries,
            self::ResusRate,
            self::CprRate,
            self::ShockRate,
            self::VentilationRate,
            self::CathlabRate,
            self::PregnancyRate,
            self::WorkAccidentRate,
            self::WithPhysicianRate,
            self::PrevalenceRate,
            self::InfectionRate,
            self::MeanTransportTime,
            self::MedianTransportTime,
            self::P25TransportTime,
            self::P75TransportTime,
            self::P90TransportTime,
            self::TransportTimeDistribution,
            self::MeasureDistribution,
        ];
    }

    /**
     * @return list<self>
     */
    public static function enabledAllocationsCatalog(): array
    {
        return array_values(array_filter(
            self::allocationsCatalog(),
            static fn (self $key): bool => $key->isEnabledInStepOne(),
        ));
    }

    /**
     * @return list<self>
     */
    public static function primaryMetricChoices(): array
    {
        // The measure box plot is offered only with a measure the user may see (AllocationsCapabilitiesProvider).
        return array_values(array_filter(
            self::enabledAllocationsCatalog(),
            static fn (self $key): bool => !$key->isShareDisplay() && self::MeasureDistribution !== $key,
        ));
    }

    /**
     * @return list<self>
     */
    public static function hospitalsCatalog(): array
    {
        return [
            self::HospitalCount,
            self::PercentOfTotal,
            self::SumBeds,
            self::AvgBeds,
            self::MinBeds,
            self::MaxBeds,
            self::TotalAllocations,
            self::AvgAllocationsPerHospital,
            self::MinAllocations,
            self::MaxAllocations,
            self::BedsDistribution,
            self::AllocationsPerHospitalDistribution,
            self::TransportTimePerHospitalDistribution,
        ];
    }

    /**
     * @return list<self>
     */
    public static function enabledHospitalsCatalog(): array
    {
        return self::hospitalsCatalog();
    }

    /**
     * @return list<self>
     */
    public static function primaryHospitalMetricChoices(): array
    {
        return array_values(array_filter(
            self::enabledHospitalsCatalog(),
            static fn (self $key): bool => !$key->isShareDisplay(),
        ));
    }

    public static function defaultFor(AnalysisDataSourceKey $dataSourceKey): self
    {
        return match ($dataSourceKey) {
            AnalysisDataSourceKey::Allocations => self::AllocationCount,
            AnalysisDataSourceKey::Hospitals => self::HospitalCount,
        };
    }

    public function explorerGroupTranslationKey(): string
    {
        return match ($this) {
            self::AllocationCount, self::HospitalCount => 'stats.analysis_explorer.metric_group.counts',
            self::PrevalenceRate => 'stats.analysis_explorer.metric_group.shares',
            self::ResusRate,
            self::CprRate,
            self::ShockRate,
            self::VentilationRate,
            self::CathlabRate,
            self::PregnancyRate,
            self::WorkAccidentRate,
            self::WithPhysicianRate,
            self::InfectionRate => 'stats.analysis_explorer.metric_group.clinical_rates',
            self::SumBeds,
            self::AvgBeds,
            self::MinBeds,
            self::MaxBeds,
            self::BedsDistribution => 'stats.analysis_explorer.metric_group.beds',
            self::TotalAllocations,
            self::AvgAllocationsPerHospital,
            self::MinAllocations,
            self::MaxAllocations,
            self::AllocationsPerHospitalDistribution => 'stats.analysis_explorer.metric_group.allocations',
            self::TransportTimeDistribution,
            self::TransportTimePerHospitalDistribution,
            self::MeanTransportTime,
            self::MedianTransportTime,
            self::P25TransportTime,
            self::P75TransportTime,
            self::P90TransportTime => 'stats.analysis_explorer.metric_group.transport_times',
            default => 'stats.analysis_explorer.metric_group.counts',
        };
    }

    /**
     * @param list<self> $metricKeys
     *
     * @return list<string>
     */
    public static function additionalTableMetricValues(array $metricKeys, self $visualMetricKey): array
    {
        $values = [];
        foreach ($metricKeys as $metricKey) {
            if ($metricKey === $visualMetricKey || $metricKey->isShareDisplay()) {
                continue;
            }

            $values[] = $metricKey->value;
        }

        return $values;
    }
}
