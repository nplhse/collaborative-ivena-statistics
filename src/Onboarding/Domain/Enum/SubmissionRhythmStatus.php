<?php

declare(strict_types=1);

namespace App\Onboarding\Domain\Enum;

/**
 * Whether the hospitals a participant owns have a chosen submission rhythm (#2204, ADR 051). A participant who owns
 * no hospital they may edit has nothing to choose.
 */
enum SubmissionRhythmStatus: string
{
    case NotApplicable = 'not_applicable';
    case Missing = 'missing';
    case Chosen = 'chosen';
}
