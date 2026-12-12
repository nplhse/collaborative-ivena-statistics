<?php

declare(strict_types=1);

namespace App\Onboarding\Application\WhatsNew;

/**
 * The "What's new for you" card of one release in the onboarding overview (#2476). $reached counts the accounts the
 * card is meant for (older than the release, at least one item applies), whether or not they saw it; $openedAny is
 * null when clicks were not recorded for the release.
 *
 * @psalm-suppress PossiblyUnusedProperty Read by the admin onboarding overview template.
 */
final readonly class WhatsNewReleaseOverview
{
    /**
     * @param list<WhatsNewItemOverview> $items
     */
    public function __construct(
        public string $releaseKey,
        public \DateTimeImmutable $installedAt,
        public int $reached,
        public ?int $openedAny,
        public int $dismissed,
        public array $items,
    ) {
    }

    /**
     * Share of the reached users in percent, null when nobody was reached or the number is not recorded.
     *
     * @psalm-suppress PossiblyUnusedMethod Called by the admin onboarding overview template.
     */
    public function percentOfReached(?int $count): ?float
    {
        return null === $count || 0 === $this->reached ? null : $count * 100 / $this->reached;
    }
}
