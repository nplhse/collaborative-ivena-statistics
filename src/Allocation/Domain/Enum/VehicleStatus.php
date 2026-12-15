<?php

declare(strict_types=1);

namespace App\Allocation\Domain\Enum;

/**
 * Review status of a vehicle spelling (ADR 054).
 */
enum VehicleStatus: string
{
    case PROPOSED = 'proposed';
    case CONFIRMED = 'confirmed';
    case REJECTED = 'rejected';
}
