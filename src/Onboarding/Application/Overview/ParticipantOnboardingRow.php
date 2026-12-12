<?php

declare(strict_types=1);

namespace App\Onboarding\Application\Overview;

use App\Onboarding\Domain\Enum\OnboardingStepKey;

/**
 * One participant in the onboarding overview (#2476), as the dashboard card sees them. $currentStep is the first step
 * that is not done (null when all are done); $lastActivityAt is the latest stored completion of a step that counts.
 *
 * @psalm-suppress PossiblyUnusedProperty Read by the admin onboarding overview template.
 */
final readonly class ParticipantOnboardingRow
{
    public function __construct(
        public int $userId,
        public string $username,
        public ?string $displayName,
        public \DateTimeImmutable $registeredAt,
        public int $completedSteps,
        public int $totalSteps,
        public ?OnboardingStepKey $currentStep,
        public ?\DateTimeImmutable $lastActivityAt,
        public string $email = '',
    ) {
    }

    public function status(): OnboardingProgressStatus
    {
        return match (true) {
            $this->completedSteps >= $this->totalSteps => OnboardingProgressStatus::Completed,
            0 === $this->completedSteps => OnboardingProgressStatus::NotStarted,
            default => OnboardingProgressStatus::InProgress,
        };
    }

    public function name(): string
    {
        return $this->displayName ?? $this->username;
    }

    /**
     * Whether the search term is part of the name, username or e-mail address, ignoring case.
     */
    public function matches(string $search): bool
    {
        return array_any(
            [$this->displayName ?? '', $this->username, $this->email],
            static fn (string $value): bool => false !== mb_stripos($value, $search),
        );
    }
}
