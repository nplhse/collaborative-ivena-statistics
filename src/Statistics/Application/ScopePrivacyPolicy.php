<?php

declare(strict_types=1);

namespace App\Statistics\Application;

/**
 * Minimum group sizes that protect the figures of single hospitals.
 */
final class ScopePrivacyPolicy
{
    /**
     * Minimum number of distinct hospitals behind a state, dispatch area or hospital cohort scope and
     * behind a Case Flow destination pool. With two hospitals, a participant who knows the figures of
     * their own hospital could subtract them from the group total and get those of the other one (#934).
     */
    public const int MIN_HOSPITALS = 3;

    /**
     * Minimum number of contributing hospitals that are not the viewer's own, after all filters and the period
     * (#1547, D11). Otherwise a participant with two of three hospitals could subtract them from the total.
     */
    public const int MIN_FOREIGN_HOSPITALS = 2;

    /**
     * Largest share one foreign hospital may hold of the cases that remain after the viewer's own hospitals are
     * removed (#1547, D11). Above it the remaining total is in effect that one hospital's figure.
     */
    public const float MAX_FOREIGN_HOSPITAL_SHARE = 0.85;

    /**
     * Cells of a cross-hospital result with fewer cases are shown as "< 10" instead of the number (#1858). Case Flow
     * uses the same threshold for its cells.
     */
    public const int MIN_CASES_PER_CELL = 10;

    /**
     * Cells of a cross-hospital result with fewer contributing hospitals (or fewer than MIN_FOREIGN_HOSPITALS foreign
     * ones) are shown as "< 3 hospitals" instead of the number (#1858).
     */
    public const int MIN_HOSPITALS_PER_CELL = self::MIN_HOSPITALS;

    /**
     * Medians, quartiles, minimum and maximum of values per hospital (allocations per hospital, median transport time per
     * hospital) need at least this many hospitals with allocations in the group (#2821, #3198). With fewer, they point to
     * the values of single hospitals.
     */
    public const int MIN_HOSPITALS_FOR_LOCATION_MEASURES = 10;
}
