<?php

declare(strict_types=1);

namespace App\Allocation\Application\FreeText\Extraction;

use App\Allocation\Domain\Enum\VehicleType;

/**
 * Proposed vehicle type of a call sign (ADR 054): a written prefix wins; otherwise the middle group decides. The
 * middle-group scheme is derived from the data (#2557) and changes only with a new extractor version.
 */
final class VehicleTypeRule
{
    /** @var array<int, VehicleType> */
    private const array MIDDLE_GROUPS = [
        82 => VehicleType::NEF,
        83 => VehicleType::RTW,
        84 => VehicleType::RTW,
        85 => VehicleType::KTW,
        91 => VehicleType::KTW,
        92 => VehicleType::KTW,
        93 => VehicleType::KTW,
    ];

    public static function propose(CallSignOccurrence $occurrence): VehicleType
    {
        $fromPrefix = $occurrence->writtenPrefix?->vehicleType();
        if ($fromPrefix instanceof VehicleType) {
            return $fromPrefix;
        }

        return self::fromMiddleGroup($occurrence->middleGroup());
    }

    public static function fromMiddleGroup(?int $middleGroup): VehicleType
    {
        if (null === $middleGroup) {
            return VehicleType::UNKNOWN;
        }

        return self::MIDDLE_GROUPS[$middleGroup] ?? VehicleType::UNKNOWN;
    }
}
