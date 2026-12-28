<?php

declare(strict_types=1);

namespace App\Allocation\Application\Security;

/**
 * Permissions of the indication review; the rules are in IndicationRawReviewVoter.
 */
final class IndicationRawReviewAttribute
{
    public const string VIEW = 'INDICATION_RAW_REVIEW_VIEW';

    public const string EDIT_MATCH = 'INDICATION_RAW_REVIEW_EDIT_MATCH';

    public const string REVIEW = 'INDICATION_RAW_REVIEW';
}
