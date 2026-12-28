<?php

declare(strict_types=1);

namespace App\Allocation\Application\Explore\Catalog;

/**
 * Maps catalog detail objects to allocation_stats_projection filter columns.
 */
enum CatalogDimensionKey: string
{
    case SecondaryTransport = 'secondary_transport';
    case Indication = 'indication';
    case Department = 'department';
    case Speciality = 'speciality';
    case Assignment = 'assignment';
    case Occasion = 'occasion';
    case Infection = 'infection';
    case DispatchArea = 'dispatch_area';
    case State = 'state';
    case Hospital = 'hospital';

    public function projectionColumn(): string
    {
        return match ($this) {
            self::SecondaryTransport => 'secondary_transport_id',
            self::Indication => 'indication_normalized_id',
            self::Department => 'department_id',
            self::Speciality => 'speciality_id',
            self::Assignment => 'assignment_id',
            self::Occasion => 'occasion_id',
            self::Infection => 'infection_id',
            self::DispatchArea => 'dispatch_area_id',
            self::State => 'state_id',
            self::Hospital => 'hospital_id',
        };
    }

    /**
     * Every allocation has an entry of this dimension, so the entries add up to all allocations, and the share of a
     * shown entry gives the total away (#2922). The hospital is left out: its page shows its figures only with View
     * permission and describes one hospital on purpose (ADR 059, section 6).
     */
    public function coversAllAllocations(): bool
    {
        return match ($this) {
            self::Assignment, self::Department, self::DispatchArea, self::Speciality, self::State => true,
            default => false,
        };
    }

    /**
     * The dimension whose entries can contain entries of this one completely: a dispatch area whose allocations all
     * lie in one state, a department whose allocations all have one speciality (#2922). Which entries lie within
     * which is read from the allocations, not from the reference data.
     */
    public function containingDimension(): ?self
    {
        return match ($this) {
            self::DispatchArea => self::State,
            self::Department => self::Speciality,
            default => null,
        };
    }

    /**
     * The reverse of {@see self::containingDimension()}: the dimension whose entries a page of this one can contain.
     */
    public function containedDimension(): ?self
    {
        return match ($this) {
            self::State => self::DispatchArea,
            self::Speciality => self::Department,
            default => null,
        };
    }
}
