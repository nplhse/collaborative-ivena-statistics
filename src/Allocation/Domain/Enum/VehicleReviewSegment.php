<?php

declare(strict_types=1);

namespace App\Allocation\Domain\Enum;

/**
 * Tabs of the vehicle review worklist (ADR 054): one per status of a spelling.
 */
enum VehicleReviewSegment: string
{
    case Open = 'open';
    case Confirmed = 'confirmed';
    case Rejected = 'rejected';

    public function status(): VehicleStatus
    {
        return match ($this) {
            self::Open => VehicleStatus::PROPOSED,
            self::Confirmed => VehicleStatus::CONFIRMED,
            self::Rejected => VehicleStatus::REJECTED,
        };
    }
}
