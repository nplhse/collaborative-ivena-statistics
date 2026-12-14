<?php

declare(strict_types=1);

namespace App\Onboarding\Application\Overview;

/**
 * Where a participant stands in the onboarding (#2476): no step done, some steps done, or all steps done.
 */
enum OnboardingProgressStatus: string
{
    case Completed = 'completed';
    case InProgress = 'in_progress';
    case NotStarted = 'not_started';
}
