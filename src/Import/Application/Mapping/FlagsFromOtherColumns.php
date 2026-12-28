<?php

declare(strict_types=1);

namespace App\Import\Application\Mapping;

/**
 * Some exports (first seen from Bavaria) leave the columns for physician, ventilation and CPR empty in every row, but
 * record the information in other columns. The rules apply only to an empty column.
 */
final class FlagsFromOtherColumns
{
    private const array VEHICLE_TYPES = ['RTW', 'KTW', 'NAW'];

    private const array VENTILATED = ['B3-INV', 'B3-NIV'];

    public static function isWithPhysician(?string $transport): bool
    {
        return 'NAW' === self::normalize($transport);
    }

    public static function isVentilated(?string $breathing): bool
    {
        return \in_array(self::normalize($breathing), self::VENTILATED, true);
    }

    /**
     * Exports that name the vehicle do not record CPR. Exports with "Boden" and "Luft" do, and an empty column there
     * means no CPR.
     */
    public static function isVehicleType(?string $transport): bool
    {
        return \in_array(self::normalize($transport), self::VEHICLE_TYPES, true);
    }

    private static function normalize(?string $value): string
    {
        return strtoupper(trim((string) $value));
    }
}
