<?php

declare(strict_types=1);

namespace App\Allocation\Application\Security;

/**
 * Security attributes of the vehicle review (ADR 054), checked by VehicleReviewVoter.
 */
final class VehicleReviewAttribute
{
    /** Seeing the tool; no subject. Administrators and hospital owners. */
    public const string VIEW = 'VEHICLE_REVIEW_VIEW';

    /** Confirming or rejecting an open spelling; subject the Vehicle. Administrators, or an owner of a hospital it occurs in. */
    public const string DECIDE = 'VEHICLE_REVIEW_DECIDE';

    /** Changing or reopening a decided spelling, merging and unlinking aliases; subject the Vehicle. Administrators only. */
    public const string CORRECT = 'VEHICLE_REVIEW_CORRECT';
}
