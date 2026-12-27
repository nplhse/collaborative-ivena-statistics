<?php

declare(strict_types=1);

namespace App\Statistics\Benchmarking\Application\DTO;

enum BenchmarkMetricKey: string
{
    case Total = 'total';
    case CasesPerDay = 'cases_per_day';
    case ForcedAllocations = 'forced_allocations';
    case ForcedAllocationShare = 'forced_allocation_share';
    case WithPhysician = 'with_physician';
    case Resus = 'resus';
    case Cathlab = 'cathlab';
    case Cpr = 'cpr';
    case Ventilated = 'ventilated';
    case Shock = 'shock';
    case Infectious = 'infectious';
    case UrgencyEmergency = 'urgency_emergency';
    case Age80Plus = 'age_80_plus';
    case MedianAge = 'median_age';
    case NightDaytime = 'night_daytime';
    case Weekend = 'weekend';
    case MedianTransport = 'median_transport';
    case MeanTransport = 'mean_transport';
    case Gender = 'gender';
    case AgeGroups = 'age_groups';
    case TransportTimes = 'transport_times';
    case TransportType = 'transport_type';
    case DayTimeBuckets = 'day_time_buckets';
    case ShiftBuckets = 'shift_buckets';
    case Urgency = 'urgency';
    case IndicationMix = 'indication_mix';
    case ResourceProfile = 'resource_profile';
    case ClinicalFeatures = 'clinical_features';

    /**
     * Whether a higher value is favourable and a lower one unfavourable (#1230, #3298, product decision). All other
     * figures have no rating. The volume is only rated against an earlier period of the same scope, see
     * `_kpi_compare_tiles.html.twig`.
     */
    public function isRated(): bool
    {
        return match ($this) {
            self::WithPhysician, self::Resus, self::Cathlab => true,
            default => false,
        };
    }
}
