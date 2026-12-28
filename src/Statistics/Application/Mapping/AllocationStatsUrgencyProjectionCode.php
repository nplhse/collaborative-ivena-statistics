<?php

declare(strict_types=1);

namespace App\Statistics\Application\Mapping;

/**
 * Integer codes for urgency in allocation_stats_projection (matches allocation.urgency 1..3).
 */
enum AllocationStatsUrgencyProjectionCode: int
{
    case Emergency = 1;

    case Inpatient = 2;

    case Outpatient = 3;

    /**
     * Maps persisted allocation.urgency (int or numeric string) to a projection code.
     */
    public static function tryFromDbValue(mixed $urgency): ?self
    {
        if (null === $urgency || '' === $urgency) {
            return null;
        }

        $int = (int) $urgency;

        return self::tryFrom($int);
    }

    /**
     * Translation key of the short form, SK1 to SK3 (SC1 to SC3 in English).
     */
    public function labelTranslationKey(): string
    {
        return match ($this) {
            self::Emergency => 'label.urgency.code.emergency',
            self::Inpatient => 'label.urgency.code.inpatient',
            self::Outpatient => 'label.urgency.code.outpatient',
        };
    }
}
