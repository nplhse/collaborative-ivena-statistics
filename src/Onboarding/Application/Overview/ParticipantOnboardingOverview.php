<?php

declare(strict_types=1);

namespace App\Onboarding\Application\Overview;

use App\Onboarding\Domain\Enum\OnboardingStepKey;

/**
 * Participant onboarding for the administrators (#2476): every participant with the steps they have done, and per
 * step how many participants have done it.
 *
 * @psalm-suppress PossiblyUnusedProperty Read by the admin onboarding overview template.
 */
final readonly class ParticipantOnboardingOverview
{
    public const array SORTS = ['name', 'registered', 'progress', 'last_activity'];

    /**
     * @param list<OnboardingStepKey>        $steps
     * @param list<ParticipantOnboardingRow> $participants
     * @param array<string, int>             $completedPerStep step key => participants who have done the step
     */
    public function __construct(
        public array $steps,
        public array $participants,
        public array $completedPerStep,
    ) {
    }

    public function participantCount(): int
    {
        return \count($this->participants);
    }

    public function count(OnboardingProgressStatus $status): int
    {
        return \count(array_filter($this->participants, static fn (ParticipantOnboardingRow $row): bool => $row->status() === $status));
    }

    /**
     * Share of all participants in percent, null without participants.
     *
     * @psalm-suppress PossiblyUnusedMethod Called by the admin onboarding overview template.
     */
    public function percent(OnboardingProgressStatus $status): ?float
    {
        $total = $this->participantCount();

        return 0 === $total ? null : $this->count($status) * 100 / $total;
    }

    /** @psalm-suppress PossiblyUnusedMethod Called by the admin onboarding overview template. */
    public function completedForStep(OnboardingStepKey $step): int
    {
        return $this->completedPerStep[$step->value] ?? 0;
    }

    /**
     * Participants that match the filters (null and '' match all), sorted by one of SORTS; ties keep the order by
     * user id. $currentStep matches participants whose first open step it is.
     *
     * @return list<ParticipantOnboardingRow>
     */
    public function rows(
        ?OnboardingProgressStatus $status,
        ?OnboardingStepKey $currentStep,
        string $search,
        string $sort,
        bool $descending,
    ): array {
        $search = trim($search);
        $rows = array_values(array_filter(
            $this->participants,
            static fn (ParticipantOnboardingRow $row): bool => (!$status instanceof OnboardingProgressStatus || $row->status() === $status)
                && (!$currentStep instanceof OnboardingStepKey || $row->currentStep === $currentStep)
                && ('' === $search || $row->matches($search)),
        ));

        usort($rows, static function (ParticipantOnboardingRow $a, ParticipantOnboardingRow $b) use ($sort, $descending): int {
            $order = match ($sort) {
                'name' => strnatcasecmp($a->name(), $b->name()),
                'progress' => $a->completedSteps <=> $b->completedSteps,
                'last_activity' => $a->lastActivityAt <=> $b->lastActivityAt,
                default => $a->registeredAt <=> $b->registeredAt,
            };

            return 0 !== $order ? ($descending ? -$order : $order) : $a->userId <=> $b->userId;
        });

        return $rows;
    }
}
