<?php

declare(strict_types=1);

namespace App\Allocation\Domain\Enum;

/**
 * Type of an EMS vehicle named in the IVENA free text (ADR 054).
 */
enum VehicleType: string
{
    case RTW = 'rtw';
    case NEF = 'nef';
    case KTW = 'ktw';
    case ITW = 'itw';
    case NAW = 'naw';
    case RTH = 'rth';
    case UNKNOWN = 'unknown';
}
