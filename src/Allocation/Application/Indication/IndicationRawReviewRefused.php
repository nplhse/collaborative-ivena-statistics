<?php

declare(strict_types=1);

namespace App\Allocation\Application\Indication;

/**
 * A review step is not possible in the indication's current state, for example because someone else decided it
 * meanwhile (#1983). The reason is a translation key in the `allocation` domain for the page; the message stays
 * English for logs.
 */
final class IndicationRawReviewRefused extends \DomainException
{
    public const string NOT_UNREVIEWED = 'flash.indication.review.refused.not_unreviewed';
    public const string CANNOT_MATCH_DIRECTLY = 'flash.indication.review.refused.cannot_match_directly';
    public const string NOT_AWAITING_REVIEW = 'flash.indication.review.refused.not_awaiting_review';
    public const string NO_PROPOSED_TARGET = 'flash.indication.review.refused.no_proposed_target';
    public const string TARGET_CHANGED = 'flash.indication.review.refused.target_changed';
    public const string NOT_MATCHED = 'flash.indication.review.refused.not_matched';
    public const string SAME_TARGET = 'flash.indication.review.refused.same_target';
    public const string ALREADY_DECIDED = 'flash.indication.review.refused.already_decided';
    public const string CORRECTION_PENDING = 'flash.indication.review.refused.correction_pending';
    public const string CANNOT_REOPEN = 'flash.indication.review.refused.cannot_reopen';

    public function __construct(
        public readonly string $reason,
        string $message,
    ) {
        parent::__construct($message);
    }
}
