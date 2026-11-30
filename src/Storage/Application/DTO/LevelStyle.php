<?php

declare(strict_types=1);

namespace App\Storage\Application\DTO;

use App\Storage\Domain\Enum\CapacityLevel;

/**
 * Bootstrap contextual style for a capacity level, the same on the card, the page and the meters.
 *
 * Notice is blue (info), not yellow: from 80 % the installation is still healthy (ADR 017); yellow starts at warning.
 */
final class LevelStyle
{
    public static function for(CapacityLevel $level): string
    {
        return match ($level) {
            CapacityLevel::Normal => 'success',
            CapacityLevel::Notice => 'info',
            CapacityLevel::Warning => 'warning',
            CapacityLevel::Critical, CapacityLevel::Exceeded => 'danger',
            CapacityLevel::Unknown => 'secondary',
        };
    }
}
