<?php

declare(strict_types=1);

namespace App\Onboarding\Application\Overview;

use App\Onboarding\Domain\Enum\OnboardingStepKey;

/**
 * One step on the admin detail page of a participant (#2476); $completedAt is the stored completion, also when the
 * step does not count (a stored step 1 without clinic access).
 */
final readonly class ParticipantStepView
{
    public function __construct(
        public OnboardingStepKey $key,
        public OnboardingStepState $state,
        public ?\DateTimeImmutable $completedAt,
    ) {
    }
}
