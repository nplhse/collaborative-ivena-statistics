<?php

declare(strict_types=1);

namespace App\Allocation\Application\Security;

/**
 * Attributes of the referring hospital review (ADR 054, section 7), voted by ReferringReviewVoter.
 */
final class ReferringReviewAttribute
{
    /** Seeing the tool; no subject. Administrators and hospital owners. */
    public const string VIEW = 'REFERRING_REVIEW_VIEW';

    /** Deciding an open term; subject the ReferringTerm. Administrators, or an owner of a hospital it occurs in. */
    public const string DECIDE = 'REFERRING_REVIEW_DECIDE';

    /** Changing or reopening a decided term; subject the ReferringTerm. Administrators only. */
    public const string CORRECT = 'REFERRING_REVIEW_CORRECT';
}
