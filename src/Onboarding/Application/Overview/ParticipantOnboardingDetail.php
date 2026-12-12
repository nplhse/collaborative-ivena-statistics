<?php

declare(strict_types=1);

namespace App\Onboarding\Application\Overview;

/**
 * The onboarding of one account for the admin detail page (#2476). An account without the participant role has no
 * steps ($row is null) but can still have What's new records.
 *
 * @psalm-suppress PossiblyUnusedProperty Read by the admin onboarding detail template.
 */
final readonly class ParticipantOnboardingDetail
{
    /**
     * @param list<ParticipantStepView> $steps
     */
    public function __construct(
        public int $userId,
        public string $username,
        public ?string $displayName,
        public string $email,
        public \DateTimeImmutable $registeredAt,
        public ?ParticipantOnboardingRow $row,
        public array $steps,
    ) {
    }
}
