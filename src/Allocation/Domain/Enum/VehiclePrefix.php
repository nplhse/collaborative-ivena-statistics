<?php

declare(strict_types=1);

namespace App\Allocation\Domain\Enum;

/**
 * Vehicle prefix written in front of a call sign in the IVENA free text (ADR 054), such as `RTW` in `RTW 3-83-1`.
 */
enum VehiclePrefix: string
{
    case RTW = 'rtw';
    case NEF = 'nef';
    case KTW = 'ktw';
    case NKTW = 'nktw';
    case NAW = 'naw';
    case ITW = 'itw';
    case RTH = 'rth';
    case FLORIAN = 'florian';

    /**
     * The vehicle type the prefix names, or null when it names none (`Florian` is only the radio name of the service).
     */
    public function vehicleType(): ?VehicleType
    {
        return match ($this) {
            self::RTW => VehicleType::RTW,
            self::NEF => VehicleType::NEF,
            self::KTW, self::NKTW => VehicleType::KTW,
            self::NAW => VehicleType::NAW,
            self::ITW => VehicleType::ITW,
            self::RTH => VehicleType::RTH,
            self::FLORIAN => null,
        };
    }
}
