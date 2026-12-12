<?php

declare(strict_types=1);

namespace App\Onboarding\Application\Overview;

/**
 * State of one onboarding step for one participant on the admin detail page (#2476), with the card's rules.
 */
enum OnboardingStepState: string
{
    /** Marked done by the participant. */
    case Done = 'done';
    /** Done through clinic access (step 1). */
    case AutoDone = 'auto_done';
    /** The participant can do it now. */
    case Open = 'open';
    /** An earlier step is still open. */
    case LockedByEarlierStep = 'locked_earlier_step';
    /** Every earlier step is done, but the participant lacks the permission the step needs. */
    case LockedByPermission = 'locked_permission';
}
