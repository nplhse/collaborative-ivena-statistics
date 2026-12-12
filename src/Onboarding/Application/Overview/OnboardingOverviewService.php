<?php

declare(strict_types=1);

namespace App\Onboarding\Application\Overview;

use App\Onboarding\Application\OnboardingStepCatalog;
use App\Onboarding\Application\OnboardingStepRules;
use App\Onboarding\Domain\Enum\OnboardingStepKey;
use App\Onboarding\Infrastructure\Query\OnboardingOverviewQuery;
use App\User\Domain\Entity\User;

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
            $completedSteps = $this->completedSteps($stored, $this->stepCatalog->hasClinicAccess($user));
            foreach ($completedSteps as $step) {
                ++$completedPerStep[$step->value];
            }

            $rows[] = $this->row($user, $userId, $stored, $completedSteps);
        }

        return new ParticipantOnboardingOverview($steps, $rows, $completedPerStep);
    }

    /**
     * Every step of one account with its state and stored completion; null for a removed or unknown account.
     */
    public function participant(int $userId): ?ParticipantOnboardingDetail
    {
        $user = $this->query->account($userId);
        if (!$user instanceof User) {
            return null;
        }

        $row = null;
        $steps = [];
        if ($this->stepCatalog->isParticipant($user)) {
            $stored = $this->query->storedCompletions($userId)[$userId] ?? [];
            $persisted = array_fill_keys(array_keys($stored), true);
            $hasClinicAccess = $this->stepCatalog->hasClinicAccess($user);
            $row = $this->row($user, $userId, $stored, $this->completedSteps($stored, $hasClinicAccess));
            $hasImportPermission = $this->stepCatalog->hasImportPermission($user);
            $hasStatisticsPermission = $this->stepCatalog->hasStatisticsPermission($user);
            $earlierStepsDone = true;

            foreach (OnboardingStepKey::orderedCases() as $step) {
                $completed = OnboardingStepRules::isCompleted($step, $hasClinicAccess, $persisted);
                $state = match (true) {
                    OnboardingStepRules::isAutoCompleted($step, $hasClinicAccess) => OnboardingStepState::AutoDone,
                    $completed => OnboardingStepState::Done,
                    OnboardingStepRules::isAvailable($step, $hasClinicAccess, $hasImportPermission, $hasStatisticsPermission, $persisted) => OnboardingStepState::Open,
                    $earlierStepsDone => OnboardingStepState::LockedByPermission,
                    default => OnboardingStepState::LockedByEarlierStep,
                };
                $earlierStepsDone = $earlierStepsDone && $completed;
                $steps[] = new ParticipantStepView($step, $state, $stored[$step->value] ?? null);
            }
        }

        return new ParticipantOnboardingDetail(
            userId: $userId,
            username: (string) $user->getUsername(),
            displayName: $user->getDisplayName(),
            email: (string) $user->getEmail(),
            registeredAt: $user->getCreatedAt(),
            row: $row,
            steps: $steps,
        );
    }

    /**
     * Steps that count as done by the card's rules.
     *
     * @param array<string, \DateTimeImmutable> $stored stored completions by step key
     *
     * @return list<OnboardingStepKey>
     */
    private function completedSteps(array $stored, bool $hasClinicAccess): array
    {
        $persisted = array_fill_keys(array_keys($stored), true);

        return array_values(array_filter(
            OnboardingStepKey::orderedCases(),
            static fn (OnboardingStepKey $step): bool => OnboardingStepRules::isCompleted($step, $hasClinicAccess, $persisted),
        ));
    }

    /**
     * @param array<string, \DateTimeImmutable> $stored         stored completions by step key
     * @param list<OnboardingStepKey>           $completedSteps steps that count as done
     */
    private function row(User $user, int $userId, array $stored, array $completedSteps): ParticipantOnboardingRow
    {
        $steps = OnboardingStepKey::orderedCases();
        $currentStep = null;
        $lastActivityAt = null;
        foreach ($steps as $step) {
            if (!\in_array($step, $completedSteps, true)) {
                $currentStep ??= $step;

                continue;
            }

            $completedAt = $stored[$step->value] ?? null;
            if (null !== $completedAt && (null === $lastActivityAt || $completedAt > $lastActivityAt)) {
                $lastActivityAt = $completedAt;
            }
        }

        return new ParticipantOnboardingRow(
            userId: $userId,
            username: (string) $user->getUsername(),
            displayName: $user->getDisplayName(),
            registeredAt: $user->getCreatedAt(),
            completedSteps: \count($completedSteps),
            totalSteps: \count($steps),
            currentStep: $currentStep,
            lastActivityAt: $lastActivityAt,
            email: (string) $user->getEmail(),
        );
    }
}
