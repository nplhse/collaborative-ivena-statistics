<?php

declare(strict_types=1);

namespace App\Allocation\Domain\Enum;

/**
 * Where the type of a vehicle spelling comes from (ADR 054).
 */
enum VehicleTypeBasis: string
{
    case PREFIX = 'prefix';
    case MIDDLE_GROUP = 'middle_group';
    case MANUAL = 'manual';
}
