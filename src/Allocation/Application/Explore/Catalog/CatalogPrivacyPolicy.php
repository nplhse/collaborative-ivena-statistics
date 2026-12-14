<?php

declare(strict_types=1);

namespace App\Allocation\Application\Explore\Catalog;

/**
 * Small-cell suppression for catalog coverage metrics. A coverage, and a year of it, needs MIN_ALLOCATIONS cases from
 * MIN_HOSPITALS hospitals, and no hospital may hold more than MAX_HOSPITAL_SHARE_PERCENT of the cases (#1860; the same
 * values as the statistics' ScopePrivacyPolicy, which the Allocation context does not depend on).
 */
final class CatalogPrivacyPolicy
{
    public const int MIN_ALLOCATIONS = 5;

    public const int MIN_HOSPITALS = 3;

    public const int MAX_HOSPITAL_SHARE_PERCENT = 85;

    public static function isSuppressed(int $allocationCount, int $hospitalCount, int $largestHospitalCount): bool
    {
        return $allocationCount > 0
            && ($allocationCount < self::MIN_ALLOCATIONS
                || $hospitalCount < self::MIN_HOSPITALS
                || $largestHospitalCount * 100 > $allocationCount * self::MAX_HOSPITAL_SHARE_PERCENT);
    }
}
