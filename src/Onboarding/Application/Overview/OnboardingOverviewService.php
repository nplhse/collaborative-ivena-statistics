<?php

declare(strict_types=1);

namespace App\Onboarding\Application\Overview;

use App\Onboarding\Application\OnboardingStepCatalog;
use App\Onboarding\Application\OnboardingStepRules;
use App\Onboarding\Domain\Enum\OnboardingStepKey;
use App\Onboarding\Infrastructure\Query\OnboardingOverviewQuery;

/**
 * Participant onboarding for the administrators (#2476), with the rules of the dashboard card: participants through
 * the role hierarchy, step 1 done through clinic access, a stored step 1 without access ignored (OnboardingStepRules).
 */
final readonly class OnboardingOverviewService
{
    /** @psalm-suppress PossiblyUnusedMethod Wired by the container. */
    public function __construct(
        private OnboardingOverviewQuery $query,
        private OnboardingStepCatalog $stepCatalog,
    ) {
    }

    public function participants(): ParticipantOnboardingOverview
    {
        $steps = OnboardingStepKey::orderedCases();
        $storedCompletions = $this->query->storedCompletions();
        $completedPerStep = array_fill_keys(array_map(static fn (OnboardingStepKey $step): string => $step->value, $steps), 0);
        $rows = [];

        foreach ($this->query->accounts() as $user) {
            $userId = $user->getId();
            if (null === $userId || !$this->stepCatalog->isParticipant($user)) {
                continue;
            }

            $stored = $storedCompletions[$userId] ?? [];
            $persisted = array_fill_keys(array_keys($stored), true);
            $hasClinicAccess = $this->stepCatalog->hasClinicAccess($user);

            $completed = 0;
            $currentStep = null;
            $lastActivityAt = null;
            foreach ($steps as $step) {
                if (!OnboardingStepRules::isCompleted($step, $hasClinicAccess, $persisted)) {
                    $currentStep ??= $step;

                    continue;
                }

                ++$completed;
                ++$completedPerStep[$step->value];
                $completedAt = $stored[$step->value] ?? null;
                if (null !== $completedAt && (null === $lastActivityAt || $completedAt > $lastActivityAt)) {
                    $lastActivityAt = $completedAt;
                }
            }

            $rows[] = new ParticipantOnboardingRow(
                userId: $userId,
                username: (string) $user->getUsername(),
                displayName: $user->getDisplayName(),
                registeredAt: $user->getCreatedAt(),
                completedSteps: $completed,
                totalSteps: \count($steps),
                currentStep: $currentStep,
                lastActivityAt: $lastActivityAt,
            );
        }

        return new ParticipantOnboardingOverview($steps, $rows, $completedPerStep);
    }
}
